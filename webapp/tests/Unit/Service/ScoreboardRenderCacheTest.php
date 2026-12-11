<?php declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Contest;
use App\Service\ConfigurationService;
use App\Service\ScoreboardRenderCache;
use App\Utils\FreezeData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class ScoreboardRenderCacheTest extends TestCase
{
    private string $directory;
    private ArrayAdapter $pool;
    private ConfigurationService $config;
    private Contest $contest;
    private ScoreboardRenderCache $cache;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/domjudge-scoreboard-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->pool = new ArrayAdapter();
        $this->config = $this->createStub(ConfigurationService::class);
        $this->config->method('get')->willReturnCallback(static fn(string $name) => $name === 'scoreboard_cache_ttl' ? 1 : false);
        $this->contest = $this->createStub(Contest::class);
        $this->contest->method('getCid')->willReturn(7);
        $this->contest->method('getFreezeData')->willReturn(new FreezeData());
        $this->cache = $this->newCache();
        $this->beginRequest($this->cache);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    private function newCache(?CacheItemPoolInterface $pool = null, ?LoggerInterface $logger = null): ScoreboardRenderCache
    {
        return new ScoreboardRenderCache($pool ?? $this->pool, $this->config, $logger ?? new NullLogger(), $this->directory, 'test');
    }

    private function beginRequest(ScoreboardRenderCache $cache, bool $marked = true): void
    {
        $cache->reset();
        $request = Request::create('/public');
        $request->attributes->set('_scoreboard_cache', $marked);
        $cache->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    }

    private function table(?callable $render = null, ?ScoreboardRenderCache $cache = null): string
    {
        $cache ??= $this->cache;
        return $cache->getTable($this->contest, [], null, $render ?? static fn() => 'rendered');
    }

    private function bodyFile(): string
    {
        $files = glob($this->directory . '/scoreboard_tables/*.cache');
        self::assertCount(1, $files);
        return $files[0];
    }

    private function ageEntry(int $seconds): void
    {
        $file = $this->bodyFile();
        $contents = file_get_contents($file);
        $entry = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        $entry['time'] = microtime(true) - $seconds;
        file_put_contents($file, json_encode($entry, JSON_THROW_ON_ERROR));
    }

    /** @return array{resource, array<int, resource>} */
    private function holdLock(bool $refresh = false): array
    {
        $locks = glob($this->directory . '/scoreboard_locks/*.lock');
        self::assertCount(1, $locks);
        $code = <<<'CHILD'
$lock = fopen($argv[1], 'c');
flock($lock, LOCK_EX);
echo "locked\n";
fflush(STDOUT);
if ($argv[2] !== '') {
    usleep(150000);
    $contents = file_get_contents($argv[2]);
    $entry = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    $entry['time'] = microtime(true);
    $entry['html'] = 'from-other-process';
    file_put_contents($argv[2] . '.tmp', json_encode($entry, JSON_THROW_ON_ERROR));
    rename($argv[2] . '.tmp', $argv[2]);
} else {
    stream_set_timeout(STDIN, 15);
    fgets(STDIN);
}
flock($lock, LOCK_UN);
fclose($lock);
CHILD;
        $process = proc_open([PHP_BINARY, '-r', $code, $locks[0], $refresh ? $this->bodyFile() : ''], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("locked\n", fgets($pipes[1]));
        return [$process, $pipes];
    }

    /** @param array{resource, array<int, resource>} $child */
    private function releaseChild(array $child): void
    {
        [$process, $pipes] = $child;
        @fwrite($pipes[0], "release\n");
        fclose($pipes[0]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
    }

    public function testMissThenHitAcrossInstances(): void
    {
        self::assertSame('rendered', $this->table());
        self::assertSame('miss', $this->cache->getLastStatus());
        $other = $this->newCache();
        $this->beginRequest($other);
        self::assertSame('rendered', $this->table(static fn() => self::fail('A hit must not render'), $other));
        self::assertSame('hit', $other->getLastStatus());
    }

    public function testStaleWhileAnotherProcessHoldsLock(): void
    {
        $this->table();
        $this->ageEntry(2);
        $child = $this->holdLock();
        try {
            self::assertSame('rendered', $this->table(static fn() => self::fail('Stale entry should be served')));
            self::assertSame('stale', $this->cache->getLastStatus());
        } finally {
            $this->releaseChild($child);
        }
    }

    public function testWaitRechecksEntryWrittenByAnotherProcess(): void
    {
        $this->table();
        $this->ageEntry(31);
        $child = $this->holdLock(true);
        try {
            self::assertSame('from-other-process', $this->table(static fn() => self::fail('Waiter should use the rebuilt entry')));
            self::assertSame('wait', $this->cache->getLastStatus());
        } finally {
            $this->releaseChild($child);
        }
    }

    public function testLockTimeoutDoesNotServeEntryOlderThanMaximumStaleAge(): void
    {
        $this->cache = new ScoreboardRenderCache($this->pool, $this->config, new NullLogger(), $this->directory, 'test', 200_000_000);
        $this->beginRequest($this->cache);
        $this->table();
        $this->ageEntry(31);
        $child = $this->holdLock();
        $start = microtime(true);
        try {
            self::assertSame('uncached', $this->table(static fn() => 'uncached'));
            self::assertSame('bypass', $this->cache->getLastStatus());
            self::assertGreaterThanOrEqual(0.15, microtime(true) - $start);
            self::assertLessThan(5, microtime(true) - $start);
        } finally {
            $this->releaseChild($child);
        }
    }

    public function testUnusableLockDirectoryRendersUncached(): void
    {
        file_put_contents($this->directory . '/scoreboard_locks', 'not a directory');
        self::assertSame('uncached', $this->table(static fn() => 'uncached'));
        self::assertSame('bypass', $this->cache->getLastStatus());
        self::assertSame([], glob($this->directory . '/scoreboard_tables/*.cache'));
    }

    public function testFailedVersionSaveDeletesVersionAndOtherInstancesBypass(): void
    {
        $pool = new class extends ArrayAdapter {
            public bool $saveFails = false;
            public function save(CacheItemInterface $item): bool
            {
                return !$this->saveFails && parent::save($item);
            }
        };
        $writer = $this->newCache($pool);
        $this->beginRequest($writer);
        $this->table(cache: $writer);
        $pool->saveFails = true;
        $writer->invalidate();
        self::assertFalse($pool->getItem('version')->isHit());
        $reader = $this->newCache($pool);
        $this->beginRequest($reader);
        self::assertSame('uncached', $this->table(static fn() => 'uncached', $reader));
        self::assertSame('bypass', $reader->getLastStatus());
    }

    public function testPoolReadFailureRendersUncached(): void
    {
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willThrowException(new \RuntimeException('pool unavailable'));
        $cache = $this->newCache($pool);
        $this->beginRequest($cache);
        self::assertSame('uncached', $this->table(static fn() => 'uncached', $cache));
        self::assertSame('bypass', $cache->getLastStatus());
    }

    /** @return iterable<string, array{'missing'|'transaction'|'obsolete'}> */
    public static function unstampableRequests(): iterable
    {
        yield 'no request' => ['missing'];
        yield 'active transaction' => ['transaction'];
        yield 'obsolete request version' => ['obsolete'];
    }

    /** @param 'missing'|'transaction'|'obsolete' $reason */
    private function makeUnstampable(string $reason): void
    {
        match ($reason) {
            'missing' => $this->cache->reset(),
            'transaction' => $this->cache->transactionStarted(),
            'obsolete' => $this->cache->invalidate(),
        };
    }

    /** @param 'missing'|'transaction'|'obsolete' $reason */
    #[DataProvider('unstampableRequests')]
    public function testUnstampableTableIsNotStored(string $reason): void
    {
        $this->makeUnstampable($reason);
        self::assertSame('uncached', $this->table(static fn() => 'uncached'));
        self::assertSame('bypass', $this->cache->getLastStatus());
        self::assertSame([], glob($this->directory . '/scoreboard_tables/*.cache'));
    }

    public function testUnmarkedAndSubrequestsDoNotReadVersion(): void
    {
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->expects(self::never())->method('getItem');
        $cache = $this->newCache($pool);
        $this->beginRequest($cache, false);
        $request = Request::create('/public');
        $request->attributes->set('_scoreboard_cache', true);
        $cache->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST));
        self::assertSame('uncached', $this->table(static fn() => 'uncached', $cache));
    }

    public function testCaptureReadsVersionWithoutConsultingConfiguration(): void
    {
        $config = $this->createMock(ConfigurationService::class);
        $config->expects(self::never())->method('get');
        $cache = new ScoreboardRenderCache($this->pool, $config, new NullLogger(), $this->directory, 'test');
        $this->beginRequest($cache);
        self::assertIsString((new \ReflectionProperty($cache, 'requestVersion'))->getValue($cache));
    }

    public function testVersionChangeDuringRenderingPreventsStorage(): void
    {
        $result = $this->table(function (): string {
            $this->cache->invalidate();
            return 'rendered';
        });
        self::assertSame('rendered', $result);
        self::assertSame('bypass', $this->cache->getLastStatus());
        self::assertSame([], glob($this->directory . '/scoreboard_tables/*.cache'));
    }
}
