<?php declare(strict_types=1);

namespace App\Tests\Unit\Integration;

use App\Doctrine\ScoreboardCacheMiddleware;
use App\Entity\AssetEntityInterface;
use App\Entity\Contest;
use App\Entity\RemovedInterval;
use App\Entity\Team;
use App\Entity\User;
use App\Service\AssetUpdateService;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use App\Service\ScoreboardRenderCache;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class ScoreboardCacheIntegrationTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ScoreboardRenderCache $cache;
    private CacheItemPoolInterface $pool;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->cache = self::getContainer()->get(ScoreboardRenderCache::class);
        $this->pool = self::getContainer()->get('scoreboard.cache');
        $this->cache->reset();
        $this->cache->invalidate();
    }

    /** @phpstan-impure */
    private function version(): string
    {
        $version = $this->pool->getItem('version')->get();
        self::assertIsString($version);
        return $version;
    }

    /** @return iterable<string, array{bool}> */
    public static function outerTransactionOutcomes(): iterable
    {
        yield 'commit' => [true];
        yield 'rollback' => [false];
    }

    #[DataProvider('outerTransactionOutcomes')]
    public function testNestedFlushDoesNotPublishOrCacheUncommittedData(bool $commit): void
    {
        self::assertTrue(\DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver::isKeepStaticConnections());
        $request = Request::create('/public');
        $request->attributes->set('_scoreboard_cache', true);
        $event = new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $this->cache->onKernelRequest($event);
        $team = $this->em->getRepository(Team::class)->findOneBy(['externalid' => 'exteam']);
        $contest = $this->em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $originalName = $team->getEffectiveName();
        $before = $this->version();
        $connection = $this->em->getConnection();
        $initialLevel = $connection->getTransactionNestingLevel();
        $pattern = self::getContainer()->getParameter('kernel.cache_dir') . '/scoreboard_tables/*.cache';
        $filesBefore = glob($pattern);
        $variant = ['baseUrl' => '/nested-test-' . bin2hex(random_bytes(8))];
        $connection->beginTransaction();
        try {
            $connection->beginTransaction();
            self::assertSame($initialLevel + 2, $connection->getTransactionNestingLevel());
            $team->setDisplayName('Nested scoreboard name');
            $this->em->flush();
            self::assertSame($before, $this->version());
            $connection->commit();
            self::assertSame($initialLevel + 1, $connection->getTransactionNestingLevel());
            self::assertSame($before, $this->version());

            $table = $this->cache->getTable($contest, $variant, null, static fn(bool $holes): string => 'Nested scoreboard name', null);
            self::assertSame('Nested scoreboard name', $this->cache->assembleTable($table));
            self::assertSame('bypass', $this->cache->getLastStatus());
            self::assertSame($filesBefore, glob($pattern));

            if ($commit) {
                $connection->commit();
                self::assertNotSame($before, $this->version());
            } else {
                $connection->rollBack();
                self::assertSame($before, $this->version());
            }

            $this->cache->reset();
            $this->cache->onKernelRequest($event);
            $this->em->refresh($team);
            $expectedName = $commit ? 'Nested scoreboard name' : $originalName;
            self::assertSame($expectedName, $team->getEffectiveName());
            $table = $this->cache->getTable($contest, $variant, null, static fn(bool $holes): string => $team->getEffectiveName(), null);
            self::assertSame($expectedName, $this->cache->assembleTable($table));
            self::assertSame('miss', $this->cache->getLastStatus());
            $table = $this->cache->getTable($contest, $variant, null, static fn() => self::fail('A hit must use committed data'), null);
            self::assertSame($expectedName, $this->cache->assembleTable($table));
            self::assertSame('hit', $this->cache->getLastStatus());
        } finally {
            while ($connection->getTransactionNestingLevel() > $initialLevel) {
                $connection->rollBack();
            }
            (new Filesystem())->remove(array_diff(glob($pattern), $filesBefore));
        }
    }

    public function testAssetUpdateInvalidatesVersionExactlyOnce(): void
    {
        $directory = sys_get_temp_dir() . '/domjudge-scoreboard-assets-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            foreach (['photo.png', 'logo.png', 'logo.svg'] as $file) {
                file_put_contents($directory . '/' . $file, 'asset');
            }
            $entity = $this->createStub(AssetEntityInterface::class);
            $entity->method('getAssetProperties')->willReturn(['photo', 'logo']);
            $entity->method('isClearAsset')->willReturn(true);
            $dj = $this->createStub(DOMJudgeService::class);
            $dj->method('fullAssetPath')->willReturnCallback(static fn(AssetEntityInterface $entity, string $property, ?string $extension): string => $directory . '/' . $property . '.' . $extension);
            $pool = $this->createMock(CacheItemPoolInterface::class);
            $pool->method('getItem')->willReturnCallback($this->pool->getItem(...));
            $pool->expects(self::once())->method('save')->willReturnCallback($this->pool->save(...));
            $cache = new ScoreboardRenderCache($pool, self::getContainer()->get(ConfigurationService::class), new NullLogger(), $directory, 'test');
            $service = new AssetUpdateService($dj, $this->createStub(EventLogService::class), $cache);
            $before = $this->version();

            $service->updateAssets($entity);

            self::assertSame([], glob($directory . '/*'));
            self::assertNotSame($before, $this->version());
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    public function testFailedCommitPublishesPendingInvalidationAndRethrows(): void
    {
        $failure = new \RuntimeException('indeterminate commit');
        $native = $this->createMock(DriverConnection::class);
        $native->method('commit')->willThrowException($failure);
        $connection = $this->wrappedConnection($native);
        $before = $this->version();
        $connection->beginTransaction();
        $this->cache->invalidate();
        try {
            $connection->commit();
            self::fail('Commit should throw');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }
        self::assertNotSame($before, $this->version());
        $after = $this->version();
        $this->cache->invalidate();
        self::assertNotSame($after, $this->version());
    }

    public function testFailedRollbackClearsPendingInvalidationAndRethrows(): void
    {
        $failure = new \RuntimeException('rollback failed');
        $native = $this->createMock(DriverConnection::class);
        $native->method('rollBack')->willThrowException($failure);
        $connection = $this->wrappedConnection($native);
        $before = $this->version();
        $connection->beginTransaction();
        $this->cache->invalidate();
        try {
            $connection->rollBack();
            self::fail('Rollback should throw');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame($before, $this->version());
        $after = $this->version();
        $this->cache->invalidate();
        self::assertNotSame($after, $this->version());
    }

    private function wrappedConnection(DriverConnection $native): DriverConnection
    {
        $driver = $this->createStub(Driver::class);
        $driver->method('connect')->willReturn($native);
        foreach ($this->em->getConnection()->getConfiguration()->getMiddlewares() as $middleware) {
            if ($middleware instanceof ScoreboardCacheMiddleware) {
                return $middleware->wrap($driver)->connect([]);
            }
        }
        self::fail('Scoreboard middleware must be registered in the real container');
    }

    public function testJudgingTimestampAloneDoesNotInvalidate(): void
    {
        $team = $this->em->getRepository(Team::class)->findOneBy(['externalid' => 'exteam']);
        $before = $this->version();
        $team->setJudgingLastStarted((string)microtime(true));
        $this->em->flush();
        self::assertSame($before, $this->version());
    }

    /** @return iterable<string, array{string}> */
    public static function loginFields(): iterable
    {
        yield 'web login' => ['setLastLogin'];
        yield 'API login' => ['setLastApiLogin'];
    }

    #[DataProvider('loginFields')]
    public function testLoginNullnessInvalidatesInBothDirections(string $setter): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'demo']);
        $user->$setter(null);
        $this->em->flush();
        $before = $this->version();
        $user->$setter('123.45');
        $this->em->flush();
        self::assertNotSame($before, $this->version());
        $before = $this->version();
        $user->$setter('234.56');
        $this->em->flush();
        self::assertSame($before, $this->version());
        $user->$setter(null);
        $this->em->flush();
        self::assertNotSame($before, $this->version());
    }

    public function testRemovedIntervalChangesInvalidateScoreboard(): void
    {
        $contest = $this->em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $before = $this->version();
        $interval = (new RemovedInterval())
            ->setContest($contest)
            ->setStarttimeString('2021-01-01 10:00:00 UTC')
            ->setEndtimeString('2021-01-01 10:01:00 UTC');
        $this->em->persist($interval);
        $this->em->flush();
        self::assertNotSame($before, $this->version());
    }
}
