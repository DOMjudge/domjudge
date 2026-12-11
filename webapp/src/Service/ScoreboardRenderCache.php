<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Contest;
use App\Utils\Scoreboard\Filter;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Shared scoreboard tables use request versions and post-commit invalidation.
 * TTL bounds freshness after unobserved database edits.
 * Single-flight rebuilds allow stale data up to MAX_STALE_SECONDS with bounded lock waits.
 */
class ScoreboardRenderCache implements ResetInterface
{
    private const VERSION_KEY = 'version';
    private const MAX_STALE_SECONDS = 30;
    private const LOCK_BUCKETS = 64;
    private const LOCK_WAIT_NANOSECONDS = 10_000_000_000;
    private const TABLE_CONFIG = [
        'enable_ranking', 'show_teams_on_scoreboard', 'score_in_seconds', 'show_flags',
        'show_affiliation_logos', 'show_affiliations', 'show_pending', 'show_teams_submissions',
        'team_column_width',
    ];

    private bool $transactionActive = false;
    private bool $pending = false;
    private bool $cacheFailed = false;
    private ?string $requestVersion = null;
    private ?string $lastStatus = null;

    public function __construct(
        #[Autowire(service: 'scoreboard.cache')]
        protected readonly CacheItemPoolInterface $cache,
        protected readonly ConfigurationService $config,
        protected readonly LoggerInterface $logger,
        #[Autowire('%kernel.cache_dir%')]
        protected readonly string $cacheDir,
        #[Autowire('%domjudge.version%')]
        protected readonly string $domjudgeVersion,
        protected readonly int $lockWaitNanoseconds = self::LOCK_WAIT_NANOSECONDS,
    ) {}

    public function reset(): void
    {
        $this->transactionActive = $this->pending = $this->cacheFailed = false;
        $this->lastStatus = $this->requestVersion = null;
    }

    #[AsEventListener(priority: 31)]
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->requestVersion = null;
        if ($event->getRequest()->attributes->get('_scoreboard_cache') !== true) {
            return;
        }
        $this->requestVersion = $this->getVersion();
    }

    public function getLastStatus(): ?string
    {
        return $this->lastStatus;
    }

    public function isEnabled(): bool
    {
        return $this->getTtl() > 0;
    }

    public function invalidate(): void
    {
        if ($this->transactionActive) {
            $this->pending = true;
        } else {
            $this->bumpVersion();
        }
    }

    public function transactionStarted(): void
    {
        $this->transactionActive = true;
    }

    public function transactionCommitted(): void
    {
        $this->transactionActive = false;
        if ($this->pending) {
            $this->pending = false;
            $this->bumpVersion();
        }
    }

    public function transactionRolledBack(): void
    {
        $this->transactionActive = $this->pending = false;
    }

    private function getTtl(): int
    {
        return (int)$this->config->get('scoreboard_cache_ttl');
    }

    private function bumpVersion(): void
    {
        if ($this->writeCache(self::VERSION_KEY, bin2hex(random_bytes(8)))) {
            return;
        }
        try {
            if ($this->cache->deleteItem(self::VERSION_KEY)) {
                return;
            }
            $this->logFailure('Could not delete scoreboard version.');
        } catch (\Throwable $e) {
            $this->logFailure($e->getMessage());
        }
    }

    /** @phpstan-impure */
    private function getVersion(): ?string
    {
        if ($this->cacheFailed || !$this->readCache(self::VERSION_KEY, $version)) {
            return null;
        }
        if (is_string($version)) {
            return $version;
        }
        $version = bin2hex(random_bytes(8));
        return $this->writeCache(self::VERSION_KEY, $version) ? $version : null;
    }

    /**
     * @param array<string, mixed> $variant
     * @param callable(): string $render
     */
    public function getTable(Contest $contest, array $variant, ?Filter $filter, callable $render): string
    {
        if ($this->cacheFailed || $this->requestVersion === null || $this->transactionActive || !$this->isEnabled() ||
            ($filter !== null && ($filter->affiliations || $filter->countries || $filter->categories || $filter->teams)) ||
            ($version = $this->getVersion()) === null) {
            return $this->renderUncached($render);
        }
        $freezeFlags = $this->freezeFlags($contest);
        $config = [];
        foreach (self::TABLE_CONFIG as $name) {
            $config[$name] = $this->config->get($name);
        }
        $context = array_intersect_key($variant, array_flip([
            'submissions_route', 'submissions_data_route', 'displayRank', 'showLegends',
        ]));
        $key = 'table_' . hash('xxh128', serialize([
            $contest->getCid(), $variant['public'] ?? false, $variant['static'] ?? false,
            $context, $variant['baseUrl'] ?? '',
            !empty($variant['static']) ? ($variant['pathInfo'] ?? '') : '',
            $freezeFlags, $config, $this->domjudgeVersion,
        ]));
        $entry = $this->load($key);
        if ($entry === false) {
            return $this->renderUncached($render);
        }
        if ($entry !== null && $this->isFresh($entry, $version)) {
            return $this->serveEntry($entry, 'hit');
        }
        if ($this->requestVersion !== $version) {
            return $this->renderUncached($render);
        }
        $lock = $this->openLock($key);
        if ($lock === null) {
            return $this->renderUncached($render);
        }
        $locked = false;
        try {
            do {
                $locked = $this->tryLock($lock);
                if ($locked === null) {
                    break;
                }
                if (!$locked && $this->canServeStale($entry)) {
                    return $this->serveEntry($entry, 'stale');
                }
                $deadline = hrtime(true) + $this->lockWaitNanoseconds;
                while ($locked === false && hrtime(true) < $deadline) {
                    usleep(10_000);
                    $locked = $this->tryLock($lock);
                }
                if ($locked === null) {
                    break;
                }
                $version = $this->getVersion();
                if ($version === null || ($entry = $this->load($key)) === false) {
                    break;
                }
                if (!$locked) {
                    if ($this->canServeStale($entry)) {
                        return $this->serveEntry($entry, 'stale');
                    }
                    break;
                }
                if ($entry !== null && $this->isFresh($entry, $version)) {
                    return $this->serveEntry($entry, 'wait');
                }
                if ($this->requestVersion !== $version) {
                    break;
                }
                $entry = $this->renderEntry($render, $this->requestVersion);
                if ($this->freezeFlags($contest) !== $freezeFlags) {
                    break;
                }
                $stored = $this->requestVersion === $this->getVersion() && $this->storeEntry($key, $entry);
                return $this->serveEntry($entry, $stored ? 'miss' : 'bypass');
            } while (false);
        } finally {
            if ($locked === true) {
                @flock($lock, LOCK_UN);
            }
            fclose($lock);
        }
        return $this->renderUncached($render);
    }

    /** @param array{version: string, time: float|int} $entry */
    private function isFresh(array $entry, string $version): bool
    {
        return $entry['version'] === $version && microtime(true) - $entry['time'] < $this->getTtl();
    }

    /** @param array{time: float|int}|null $entry */
    private function canServeStale(?array $entry): bool
    {
        return $entry !== null && microtime(true) - $entry['time'] < self::MAX_STALE_SECONDS;
    }

    /** @param array{html: string} $entry */
    private function serveEntry(array $entry, string $status): string
    {
        $this->lastStatus = $status;
        return $entry['html'];
    }

    /**
     * @param callable(): string $render
     */
    private function renderUncached(callable $render): string
    {
        $this->lastStatus = 'bypass';
        return $render();
    }

    /**
     * @param callable(): string $render
     * @phpstan-impure
     * @return array{version: string, time: float, html: string}
     */
    private function renderEntry(callable $render, string $version): array
    {
        $rendered = $render();
        return ['version' => $version, 'time' => microtime(true), 'html' => $rendered];
    }

    /** @param array{version: string, time: float|int, html: string} $entry */
    private function storeEntry(string $key, array $entry): bool
    {
        $temporary = null;
        try {
            $dir = $this->cacheDir . '/scoreboard_tables';
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException('Cannot create scoreboard table directory.');
            }
            $temporary = $dir . '/' . $key . '_' . bin2hex(random_bytes(8)) . '.tmp';
            $contents = json_encode($entry, JSON_THROW_ON_ERROR);
            if (@file_put_contents($temporary, $contents) !== strlen($contents) ||
                !@rename($temporary, $dir . '/' . $key . '.cache')) {
                throw new \RuntimeException('Cannot write scoreboard table.');
            }
            return true;
        } catch (\Throwable $e) {
            $this->logFailure($e->getMessage());
            return false;
        } finally {
            if ($temporary !== null && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * @phpstan-impure
     * @return array{version: string, time: float|int, html: string}|false|null
     */
    private function load(string $key): array|false|null
    {
        $file = $this->cacheDir . '/scoreboard_tables/' . $key . '.cache';
        if (!is_file($file)) {
            return null;
        }
        try {
            $contents = @file_get_contents($file);
            if ($contents === false) {
                throw new \RuntimeException('Cannot open scoreboard table.');
            }
            $entry = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($entry) || !is_string($entry['version'] ?? null) ||
                (!is_float($entry['time'] ?? null) && !is_int($entry['time'] ?? null)) ||
                !is_string($entry['html'] ?? null)) {
                throw new \RuntimeException('Invalid scoreboard table.');
            }
            return $entry;
        } catch (\Throwable $e) {
            $this->logFailure($e->getMessage());
            return false;
        }
    }

    private function readCache(string $key, mixed &$value): bool
    {
        try {
            $item = $this->cache->getItem($key);
            $value = $item->isHit() ? $item->get() : null;
            return true;
        } catch (\Throwable $e) {
            $this->logFailure($e->getMessage());
            $value = null;
            return false;
        }
    }

    private function writeCache(string $key, mixed $value, ?int $ttl = null): bool
    {
        try {
            $item = $this->cache->getItem($key);
            $item->set($value);
            $item->expiresAfter($ttl);
            if ($this->cache->save($item)) {
                return true;
            }
            $this->logFailure('Saving ' . $key . ' returned false.');
        } catch (\Throwable $e) {
            $this->logFailure($e->getMessage());
        }
        return false;
    }

    /*
     * Plain flock on 64 bucket files under the cache directory supports a non-blocking try and bounded wait.
     * Symfony Lock has no acquire timeout, and DOMjudge does not depend on symfony/lock.
     */
    /** @return resource|null */
    private function openLock(string $key)
    {
        $dir = $this->cacheDir . '/scoreboard_locks';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->logFailure('Cannot create scoreboard cache lock directory.');
            return null;
        }
        $bucket = hexdec(substr(hash('xxh128', $key), 0, 4)) % self::LOCK_BUCKETS;
        $lock = @fopen($dir . '/' . $bucket . '.lock', 'c');
        if ($lock !== false) {
            return $lock;
        }
        $this->logFailure('Cannot open scoreboard cache lock file.');
        return null;
    }

    /** @param resource $lock */
    private function tryLock($lock): ?bool
    {
        $wouldBlock = 0;
        $locked = @flock($lock, LOCK_EX | LOCK_NB, $wouldBlock);
        if (!$locked && !$wouldBlock) {
            $this->logFailure('Cannot lock scoreboard table.');
            return null;
        }
        return $locked;
    }

    /** @return bool[] */
    private function freezeFlags(Contest $contest): array
    {
        $freezeData = $contest->getFreezeData();
        return [
            $freezeData->started(), $freezeData->stopped(),
            $freezeData->showFrozen(), $freezeData->showFinal(), $freezeData->showFinal(true),
            $freezeData->finalized(),
        ];
    }

    private function logFailure(string $message): void
    {
        $this->cacheFailed = true;
        $this->logger->error('Could not use scoreboard render cache: {message}', ['message' => $message]);
    }
}
