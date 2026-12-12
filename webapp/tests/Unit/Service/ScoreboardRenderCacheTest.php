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

    /** @return iterable<string, array{string, string}> */
    public static function whitespaceCases(): iterable
    {
        yield 'newline runs' => ["<td> \n \t First \r\n Second \n </td>", "<td>\nFirst\nSecond\n</td>"];
        yield 'form feed' => ["<td> \f\n\f text</td>", "<td>\ntext</td>"];
        yield 'vertical tab' => ["<td> \v \n \v text</td>", "<td> \v\n\v text</td>"];
        yield 'spaces only' => ['<td>  First   Second  </td>', '<td>  First   Second  </td>'];
        yield 'attributes' => ["<td title=\"First \n  > Second\" data-name='A\n B'> \n X</td>",
            "<td title=\"First \n  > Second\" data-name='A\n B'>\nX</td>"];
        yield 'comment' => ["<!-- A\n  B --> \n X", "<!-- A\n  B -->\nX"];
        foreach (['script', 'style', 'pre', 'textarea'] as $tag) {
            yield $tag => ["<$tag title=\"A\n B\"> \n  X \n </$tag> \n Y", "<$tag title=\"A\n B\"> \n  X \n </$tag>\nY"];
        }
    }

    #[DataProvider('whitespaceCases')]
    public function testCollapseWhitespace(string $input, string $expected): void
    {
        self::assertSame($expected, ScoreboardRenderCache::collapseWhitespace($input));
        self::assertSame($expected, ScoreboardRenderCache::collapseWhitespace($expected));
    }

    public function testCollapsedTableHolesMatchBypassAndPreserveAttributes(): void
    {
        $viewer = 1;
        $render = function (bool $holes) use (&$viewer): string {
            return "prefix \n  <table class=\"scoreboard main-scoreboard\"> \n  <tr class=\"" .
                $this->cache->hole(1, $viewer, $holes, "normal\n class", "own\n class") .
                "\"> \n  <td> text \n  here </td></tr> \n </table> \n  suffix";
        };
        $parts = $this->cache->getTable($this->contest, [], null, $render, 1);
        self::assertCount(1, $parts['holes']);
        self::assertSame("own\n class", $parts['holes'][0][2]);
        $miss = $this->cache->assembleTable($parts);
        self::assertStringContainsString("prefix \n  ", $miss);
        self::assertStringEndsWith(" \n  suffix", $miss);
        self::assertStringContainsString("<td> text\nhere </td>", $miss);
        $this->beginRequest($this->cache);
        self::assertSame($miss, $this->table($render, teamId: 1));
        self::assertSame('hit', $this->cache->getLastStatus());
        $this->cache->transactionStarted();
        self::assertSame($miss, $this->table($render, teamId: 1));
        self::assertSame('bypass', $this->cache->getLastStatus());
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

    private function table(?callable $render = null, ?ScoreboardRenderCache $cache = null, ?int $teamId = null): string
    {
        $cache ??= $this->cache;
        return $cache->assembleTable($cache->getTable($this->contest, [], null, $render ?? static fn(bool $holes) => 'rendered', $teamId));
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
        $offset = strpos($contents, "\n");
        $header = json_decode(substr($contents, 0, $offset), true, 512, JSON_THROW_ON_ERROR);
        $header['time'] = microtime(true) - $seconds;
        file_put_contents($file, json_encode($header, JSON_THROW_ON_ERROR) . substr($contents, $offset));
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
    $header = json_decode(strstr($contents, "\n", true), true, 512, JSON_THROW_ON_ERROR);
    $header['time'] = microtime(true);
    $header['length'] = strlen('from-other-process');
    file_put_contents($argv[2] . '.tmp', json_encode($header, JSON_THROW_ON_ERROR) . "\nfrom-other-process");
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

    /** @return iterable<string, array{mixed}> */
    public static function invalidHoleLists(): iterable
    {
        yield 'not an array' => ['invalid'];
        yield 'not a list' => [[1 => [0, 1, 'own']]];
        yield 'tuple is not an array' => [['invalid']];
        yield 'tuple is not a list' => [[[1 => 0, 2 => 1, 3 => 'own']]];
        yield 'short tuple' => [[[0, 1]]];
        yield 'long tuple' => [[[0, 1, 'own', 'extra']]];
        yield 'offset is not an integer' => [[['0', 1, 'own']]];
        yield 'length is not an integer' => [[[0, '1', 'own']]];
        yield 'replacement is not a string' => [[[0, 1, 2]]];
        yield 'negative offset' => [[[-1, 1, 'own']]];
        yield 'negative length' => [[[0, -1, 'own']]];
        yield 'past body end' => [[[8, 1, 'own']]];
        yield 'overlapping holes' => [[[0, 2, 'own'], [1, 1, 'own']]];
        yield 'decreasing offsets' => [[[2, 0, 'own'], [1, 0, 'own']]];
    }

    /** @param array<mixed> $holes */
    private function replaceStoredHoles(array $holes): void
    {
        $file = $this->bodyFile();
        $contents = file_get_contents($file);
        $offset = strpos($contents, "\n");
        $entry = json_decode(substr($contents, 0, $offset), true, 512, JSON_THROW_ON_ERROR);
        $entry['holes'] = $holes;
        file_put_contents($file, json_encode($entry, JSON_THROW_ON_ERROR) . substr($contents, $offset));
    }

    #[DataProvider('invalidHoleLists')]
    public function testCorruptedViewerHolesRenderUncached(mixed $holes): void
    {
        $this->table(teamId: 1);
        $this->replaceStoredHoles([1 => $holes]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Could not use scoreboard render cache: {message}',
            ['message' => 'Invalid scoreboard holes.']
        );
        $reader = $this->newCache(logger: $logger);
        $this->beginRequest($reader);
        $renders = 0;
        $render = static function (bool $useHoles) use (&$renders): string {
            self::assertFalse($useHoles);
            ++$renders;
            return 'uncached';
        };
        self::assertSame('uncached', $this->table($render, $reader, 1));
        self::assertSame(1, $renders);
        self::assertSame('bypass', $reader->getLastStatus());
    }

    public function testCorruptedOtherTeamHolesDoNotPreventCacheHits(): void
    {
        $this->table(teamId: 1);
        $this->replaceStoredHoles([1 => [[0, 1, 'R']], 2 => 'invalid']);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $reader = $this->newCache(logger: $logger);
        $render = static fn() => self::fail('A hit must not render');
        foreach ([1 => 'Rendered', 3 => 'rendered'] as $teamId => $expected) {
            $this->beginRequest($reader);
            self::assertSame($expected, $this->table($render, $reader, $teamId));
            self::assertSame('hit', $reader->getLastStatus());
        }
        $this->beginRequest($reader);
        self::assertSame('rendered', $this->table($render, $reader));
        self::assertSame('hit', $reader->getLastStatus());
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

    public function testCorruptedViewerHolesAfterWaitRenderWithLockReleased(): void
    {
        $this->table(teamId: 1);
        $this->replaceStoredHoles([1 => 'invalid']);
        $this->ageEntry(31);
        $child = $this->holdLock(true);
        $renders = 0;
        try {
            $render = function (bool $holes) use (&$renders): string {
                self::assertFalse($holes);
                ++$renders;
                $locks = glob($this->directory . '/scoreboard_locks/*.lock');
                self::assertCount(1, $locks);
                $lock = fopen($locks[0], 'c');
                self::assertIsResource($lock);
                try {
                    self::assertTrue(flock($lock, LOCK_EX | LOCK_NB), 'Fallback rendering must run with the lock released');
                } finally {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
                return 'uncached';
            };
            self::assertSame('uncached', $this->table($render, teamId: 1));
            self::assertSame(1, $renders);
            self::assertSame('bypass', $this->cache->getLastStatus());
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
            self::assertSame('uncached', $this->table(static fn(bool $holes) => $holes ? 'wrong' : 'uncached'));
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
        self::assertSame('uncached', $this->table(static fn(bool $holes) => $holes ? 'wrong' : 'uncached'));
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

    public function testPostRenderVersionReadFailurePreventsStorage(): void
    {
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $reads = 0;
        $pool->expects(self::exactly(4))->method('getItem')->with('version')->willReturnCallback(function (string $key) use (&$reads): CacheItemInterface {
            if (++$reads === 4) {
                throw new \RuntimeException('pool unavailable');
            }
            return $this->pool->getItem($key);
        });
        $cache = $this->newCache($pool);
        $this->beginRequest($cache);
        $render = static function (bool $holes) use (&$reads): string {
            self::assertTrue($holes);
            self::assertSame(3, $reads);
            return 'rendered';
        };
        self::assertSame('rendered', $this->table($render, $cache));
        self::assertSame('bypass', $cache->getLastStatus());
        self::assertSame([], glob($this->directory . '/scoreboard_tables/*.cache'));
    }

    public function testMultipleHolesForOneTeamPreserveOffsetsAcrossCacheHits(): void
    {
        $constants = (new \ReflectionClass(ScoreboardRenderCache::class))->getConstants();
        $forgedMarker = $constants['HOLE_START'] . str_repeat('0', 32) . ':1' . $constants['HOLE_SEP'] .
            base64_encode('normal') . $constants['HOLE_SEP'] . base64_encode('forged-own') . $constants['HOLE_END'];
        $teamName = "Team é\u{E000}\u{E001}\u{E002}" . $forgedMarker;
        $viewer = 1;
        $renders = 0;
        $render = function (bool $holes) use (&$viewer, &$renders, $teamName): string {
            ++$renders;
            return "<table>$teamName\n" .
                $this->cache->hole(1, $viewer, $holes, 'A', 'team-one') .
                $this->cache->hole(1, $viewer, $holes, '', '+') .
                $this->cache->hole(1, $viewer, $holes, '', '-') .
                $this->cache->hole(1, $viewer, $holes, 'remove-me', '') .
                $this->cache->hole(1, $viewer, $holes, 'tail-long', 'Z') .
                $this->cache->hole(2, $viewer, $holes, 'B', 'team-two') . "</table>\n";
        };
        $first = $this->table($render, teamId: 1);
        self::assertSame('miss', $this->cache->getLastStatus());
        $viewer = 2;
        $this->beginRequest($this->cache);
        $second = $this->table($render, teamId: 2);
        self::assertSame('hit', $this->cache->getLastStatus());
        $viewer = 1;
        $this->beginRequest($this->cache);
        self::assertSame($first, $this->table($render, teamId: 1));
        self::assertSame('hit', $this->cache->getLastStatus());
        self::assertSame(1, $renders);
        self::assertSame("<table>$teamName\nteam-one+-ZB</table>\n", $first);
        self::assertSame($render(false), $first);
        $viewer = 2;
        self::assertSame("<table>$teamName\nAremove-metail-longteam-two</table>\n", $second);
        self::assertSame($render(false), $second);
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

    /** @param 'missing'|'transaction'|'obsolete' $reason */
    #[DataProvider('unstampableRequests')]
    public function testRememberDoesNotStoreUnstampableValues(string $reason): void
    {
        $this->makeUnstampable($reason);
        $calls = 0;
        $compute = static function () use (&$calls): array {
            return [++$calls];
        };
        self::assertSame([1], $this->cache->remember('filters', [7], $compute));
        self::assertSame([2], $this->cache->remember('filters', [7], $compute));
    }

    public function testRememberUsesRequestStampAndInvalidatesOnNewVersion(): void
    {
        $calls = 0;
        $compute = static function () use (&$calls): array {
            return [++$calls];
        };
        self::assertSame([1], $this->cache->remember('filters', [7], $compute));
        self::assertSame([1], $this->cache->remember('filters', [7], $compute));
        $this->cache->invalidate();
        $this->beginRequest($this->cache);
        self::assertSame([2], $this->cache->remember('filters', [7], $compute));
    }

    public function testVersionChangeDuringComputationPreventsRememberStorage(): void
    {
        $calls = 0;
        $compute = function () use (&$calls): int {
            $this->cache->invalidate();
            return ++$calls;
        };
        self::assertSame(1, $this->cache->remember('filters', [7], $compute));
        self::assertSame(2, $this->cache->remember('filters', [7], $compute));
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
        self::assertSame('filters', $cache->remember('filters', [], static fn() => 'filters'));
    }

    public function testCaptureReadsVersionWithoutConsultingConfiguration(): void
    {
        $config = $this->createMock(ConfigurationService::class);
        $config->expects(self::never())->method('get');
        $cache = new ScoreboardRenderCache($this->pool, $config, new NullLogger(), $this->directory, 'test');
        $this->beginRequest($cache);
        self::assertIsString((new \ReflectionProperty($cache, 'requestVersion'))->getValue($cache));
    }

    public function testVersionChangeDuringRenderingStoresStaleSource(): void
    {
        $version = $this->pool->getItem('version')->get();
        $result = $this->table(function (bool $holes): string {
            $this->cache->invalidate();
            return (string)$this->cache->hole(1, null, $holes, 'normal', 'own');
        }, teamId: 1);
        self::assertSame('own', $result);
        self::assertSame('update', $this->cache->getLastStatus());
        $contents = file_get_contents($this->bodyFile());
        $entry = json_decode(strstr($contents, "\n", true), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($version, $entry['version']);
        self::assertNotSame($this->pool->getItem('version')->get(), $entry['version']);
        $this->beginRequest($this->cache);
        $child = $this->holdLock();
        try {
            self::assertSame('own', $this->table(static fn() => self::fail('Stale source must not render'), teamId: 1));
            self::assertSame('stale', $this->cache->getLastStatus());
            self::assertSame($contents, file_get_contents($this->bodyFile()));
        } finally {
            $this->releaseChild($child);
        }
        self::assertSame('rebuilt', $this->table(static fn() => 'rebuilt'));
        self::assertSame('miss', $this->cache->getLastStatus());
        $entry = json_decode(strstr(file_get_contents($this->bodyFile()), "\n", true), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($this->pool->getItem('version')->get(), $entry['version']);
    }

    /** @return iterable<string, array{bool}> */
    public static function versionChanges(): iterable
    {
        yield 'unchanged' => [false];
        yield 'changed during render' => [true];
    }

    #[DataProvider('versionChanges')]
    public function testStoredEntryTimeIsRenderStart(bool $invalidate): void
    {
        $before = microtime(true);
        $inside = null;
        $this->table(function () use (&$inside, $invalidate): string {
            $inside = microtime(true);
            if ($invalidate) {
                $this->cache->invalidate();
            }
            usleep(10_000);
            return 'rendered';
        });
        $entry = json_decode(strstr(file_get_contents($this->bodyFile()), "\n", true), true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual($before, $entry['time']);
        self::assertLessThanOrEqual($inside, $entry['time']);
        self::assertSame($invalidate ? 'update' : 'miss', $this->cache->getLastStatus());
    }

    /** @return iterable<string, array{?int, bool}> */
    public static function obsoleteRequests(): iterable
    {
        foreach ([false, true] as $underLock) {
            $where = $underLock ? 'under lock' : 'before lock';
            yield "usable stale entry $where" => [2, $underLock];
            yield "expired stale entry $where" => [31, $underLock];
            yield "no entry $where" => [null, $underLock];
        }
    }

    #[DataProvider('obsoleteRequests')]
    public function testObsoleteRequestServesStaleWhenUsable(?int $age, bool $underLock): void
    {
        $contents = null;
        if ($age !== null) {
            $this->table();
            $this->ageEntry($age);
            $contents = file_get_contents($this->bodyFile());
        }
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $reads = 0;
        $pool->method('getItem')->willReturnCallback(function (string $key) use (&$reads): CacheItemInterface {
            if ($key === 'version' && ++$reads === 2) {
                $this->cache->invalidate();
            }
            return $this->pool->getItem($key);
        });
        $reader = $this->newCache($underLock ? $pool : null);
        $this->beginRequest($reader);
        $reads = 0;
        if (!$underLock) {
            $this->cache->invalidate();
        }
        $render = static function (bool $holes): string {
            self::assertFalse($holes);
            return 'uncached';
        };
        $usable = $age !== null && $age < 30;
        self::assertSame($usable ? 'rendered' : 'uncached', $this->table(
            $usable ? static fn() => self::fail('Usable stale entry must not render') : $render,
            $reader
        ));
        self::assertSame($usable ? 'stale' : 'bypass', $reader->getLastStatus());
        if ($contents !== null) {
            self::assertSame($contents, file_get_contents($this->bodyFile()));
        } else {
            self::assertSame([], glob($this->directory . '/scoreboard_tables/*.cache'));
        }
    }

    public function testVersionChangeWhileWaitingServesStaleSource(): void
    {
        $this->table();
        $this->ageEntry(31);
        $version = $this->pool->getItem('version')->get();
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $reads = 0;
        $pool->method('getItem')->willReturnCallback(function (string $key) use (&$reads): CacheItemInterface {
            if ($key === 'version' && ++$reads === 2) {
                $this->cache->invalidate();
            }
            return $this->pool->getItem($key);
        });
        $reader = $this->newCache($pool);
        $this->beginRequest($reader);
        $reads = 0;
        $child = $this->holdLock(true);
        try {
            self::assertSame('from-other-process', $this->table(static fn() => self::fail('Waiter must use stale source'), $reader));
            self::assertSame('stale', $reader->getLastStatus());
            $entry = json_decode(strstr(file_get_contents($this->bodyFile()), "\n", true), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($version, $entry['version']);
            self::assertNotSame($this->pool->getItem('version')->get(), $entry['version']);
        } finally {
            $this->releaseChild($child);
        }
    }

    public function testObsoleteRequestDoesNotOverwriteNewerEntry(): void
    {
        $this->table();
        $this->cache->invalidate();
        $writer = $this->newCache();
        $this->beginRequest($writer);
        self::assertSame('newer', $this->table(static fn() => 'newer', $writer));
        $this->ageEntry(2);
        $contents = file_get_contents($this->bodyFile());
        self::assertSame('newer', $this->table(static fn() => self::fail('Newer entry must not be overwritten')));
        self::assertSame('stale', $this->cache->getLastStatus());
        self::assertSame($contents, file_get_contents($this->bodyFile()));
        $this->ageEntry(31);
        $contents = file_get_contents($this->bodyFile());
        self::assertSame('uncached', $this->table(static function (bool $holes): string {
            self::assertFalse($holes);
            return 'uncached';
        }));
        self::assertSame('bypass', $this->cache->getLastStatus());
        self::assertSame($contents, file_get_contents($this->bodyFile()));
    }
}
