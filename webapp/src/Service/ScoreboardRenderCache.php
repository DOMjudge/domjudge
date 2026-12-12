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
use Twig\Attribute\AsTwigFunction;
use Twig\Markup;

/**
 * Shared scoreboard tables use request versions and post-commit invalidation.
 * TTL bounds freshness after unobserved database edits.
 * Single-flight rebuilds allow stale data up to MAX_STALE_SECONDS with bounded lock waits.
 * Nonce-marked own-team holes preserve highlighting.
 */
class ScoreboardRenderCache implements ResetInterface
{
    private const HOLE_START = "\u{E000}";
    private const HOLE_SEP   = "\u{E001}";
    private const HOLE_END   = "\u{E002}";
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
    private ?string $holeNonce = null;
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
        $this->holeNonce = $this->lastStatus = $this->requestVersion = null;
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

    /**
     * @param array<mixed> $keyParts
     * @param callable(): mixed $compute
     * @phpstan-impure
     */
    public function remember(string $name, array $keyParts, callable $compute): mixed
    {
        if ($this->cacheFailed || $this->requestVersion === null || $this->transactionActive ||
            !$this->isEnabled() || ($version = $this->getVersion()) === null) {
            return $compute();
        }
        $key = 'value_' . hash('xxh128', serialize([$name, $keyParts]));
        if (!$this->readCache($key, $entry)) {
            return $compute();
        }
        if (is_array($entry) && ($entry['version'] ?? null) === $version && array_key_exists('value', $entry)) {
            return $entry['value'];
        }
        $value = $compute();
        if ($this->requestVersion === $this->getVersion()) {
            $this->writeCache($key, ['version' => $this->requestVersion, 'value' => $value], $this->getTtl());
        }
        return $value;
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
     * @param callable(bool): string $render
     * @return array{body: string, holes: list<array{int, int, string}>}
     */
    public function getTable(Contest $contest, array $variant, ?Filter $filter, callable $render, ?int $myTeamId): array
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
            return $this->serveEntry($entry, $myTeamId, 'hit') ?? $this->renderUncached($render);
        }
        if ($this->requestVersion !== $version) {
            if ($this->canServeStale($entry)) {
                return $this->serveEntry($entry, $myTeamId, 'stale') ?? $this->renderUncached($render);
            }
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
                    if (($served = $this->serveEntry($entry, $myTeamId, 'stale')) !== null) {
                        return $served;
                    }
                    break;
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
                        if (($served = $this->serveEntry($entry, $myTeamId, 'stale')) !== null) {
                            return $served;
                        }
                        break;
                    }
                    break;
                }
                if ($entry !== null && $this->isFresh($entry, $version)) {
                    if (($served = $this->serveEntry($entry, $myTeamId, 'wait')) !== null) {
                        return $served;
                    }
                    break;
                }
                if ($this->requestVersion !== $version) {
                    if ($this->canServeStale($entry)) {
                        if (($served = $this->serveEntry($entry, $myTeamId, 'stale')) !== null) {
                            return $served;
                        }
                    }
                    break;
                }
                $entry = $this->renderEntry($render, $this->requestVersion);
                if ($entry === null || $this->freezeFlags($contest) !== $freezeFlags) {
                    break;
                }
                $version = $this->getVersion();
                $stored = $version !== null && $this->storeEntry($key, $entry);
                $status = $stored ? ($this->requestVersion === $version ? 'miss' : 'update') : 'bypass';
                if (($served = $this->serveEntry($entry, $myTeamId, $status)) !== null) {
                    return $served;
                }
                break;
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

    /**
     * @param array{html: string, holes: array<mixed>} $entry
     * @return array{body: string, holes: list<array{int, int, string}>}|null
     */
    private function serveEntry(array $entry, ?int $myTeamId, string $status): ?array
    {
        $holes = $myTeamId === null ? [] : ($entry['holes'][$myTeamId] ?? []);
        if (!is_array($holes) || !array_is_list($holes)) {
            $this->logFailure('Invalid scoreboard holes.');
            return null;
        }
        $position = 0;
        $validatedHoles = [];
        foreach ($holes as $hole) {
            if (!is_array($hole) || !array_is_list($hole) || count($hole) !== 3 ||
                !is_int($hole[0]) || !is_int($hole[1]) || !is_string($hole[2]) ||
                $hole[0] < $position || $hole[1] < 0 || $hole[0] + $hole[1] > strlen($entry['html'])) {
                $this->logFailure('Invalid scoreboard holes.');
                return null;
            }
            $position = $hole[0] + $hole[1];
            $validatedHoles[] = [$hole[0], $hole[1], $hole[2]];
        }
        $this->lastStatus = $status;
        return ['body' => $entry['html'], 'holes' => $validatedHoles];
    }

    /**
     * Emit a nonce-marked hole during cached rendering, or select the viewer's variant directly.
     * Both variants are raw HTML; callers must escape any untrusted values.
     * Place holes inside tag attribute values to keep cached and uncached output
     * byte-identical after whitespace collapsing.
     */
    #[AsTwigFunction('scoreboardHole', isSafe: ['html'])]
    public function hole(?int $teamId, ?int $myTeamId, bool $holes, string $normal, string $ownTeam): Markup
    {
        if ($holes && $this->holeNonce !== null && $teamId !== null) {
            return new Markup(self::HOLE_START . $this->holeNonce . ':' . $teamId . self::HOLE_SEP .
                base64_encode($normal) . self::HOLE_SEP . base64_encode($ownTeam) . self::HOLE_END, 'UTF-8');
        }
        return new Markup($teamId !== null && $teamId === $myTeamId ? $ownTeam : $normal, 'UTF-8');
    }

    public static function collapseWhitespace(string $html): string
    {
        return preg_replace(<<<'REGEX'
~(?:
    <!-- .*? -->
    | <(script|style|pre|textarea)\b (?:[^"'<>]++|"[^"]*"|'[^']*')* > .*? </\1\s*>
    | < (?:[^"'<>]++|"[^"]*"|'[^']*')* >
)(*SKIP)(*F)
| [\t \f]*+ [\r\n] [\t \f\r\n]*+
~isx
REGEX, "\n", $html) ?? $html;
    }

    private static function collapseTableWhitespace(string $html): string
    {
        $start = strpos($html, '<table class="scoreboard main-scoreboard');
        $end = $start === false ? false : strpos($html, '</table>', $start);
        if ($start === false || $end === false) {
            return $html;
        }
        $length = $end + strlen('</table>') - $start;
        return substr_replace($html, self::collapseWhitespace(substr($html, $start, $length)), $start, $length);
    }

    /**
     * @param callable(bool): string $render
     * @return array{body: string, holes: list<array{int, int, string}>}
     */
    private function renderUncached(callable $render): array
    {
        $this->lastStatus = 'bypass';
        return ['body' => self::collapseTableWhitespace($render(false)), 'holes' => []];
    }

    /**
     * @param callable(bool): string $render
     * @phpstan-impure
     * @return array{version: string, time: float, html: string, holes: array<int, list<array{int, int, string}>>}|null
     */
    private function renderEntry(callable $render, string $version): ?array
    {
        $nonce = bin2hex(random_bytes(16));
        $previousNonce = $this->holeNonce;
        $this->holeNonce = $nonce;
        $renderStart = microtime(true);
        try {
            $rendered = self::collapseTableWhitespace($render(true));
        } finally {
            $this->holeNonce = $previousNonce;
        }
        return $this->parse($rendered, $version, $nonce, $renderStart);
    }

    /**
     * @return array{version: string, time: float, html: string, holes: array<int, list<array{int, int, string}>>}|null
     */
    private function parse(string $rendered, string $version, string $nonce, float $renderStart): ?array
    {
        $html = '';
        $holes = [];
        $offset = 0;
        $prefix = self::HOLE_START . $nonce . ':';
        while (($start = strpos($rendered, $prefix, $offset)) !== false) {
            $end = strpos($rendered, self::HOLE_END, $start);
            if ($end === false) {
                return null;
            }
            $inner = substr($rendered, $start + strlen($prefix), $end - $start - strlen($prefix));
            $parts = explode(self::HOLE_SEP, $inner);
            if (count($parts) !== 3 || !ctype_digit($parts[0])) {
                return null;
            }
            $normal = base64_decode($parts[1], true);
            $ownTeam = base64_decode($parts[2], true);
            if ($normal === false || $ownTeam === false) {
                return null;
            }
            $html .= substr($rendered, $offset, $start - $offset);
            if ($normal !== $ownTeam) {
                $holes[(int)$parts[0]][] = [strlen($html), strlen($normal), $ownTeam];
            }
            $html .= $normal;
            $offset = $end + strlen(self::HOLE_END);
        }
        $html .= substr($rendered, $offset);
        return ['version' => $version, 'time' => $renderStart, 'html' => $html, 'holes' => $holes];
    }

    /**
     * Join the page prefix, table slices and replacements, and page suffix once.
     *
     * @param array{body: string, holes: list<array{int, int, string}>} $table
     */
    public function assembleTable(array $table, string $prefix = '', string $suffix = ''): string
    {
        $html = $table['body'];
        if (empty($table['holes'])) {
            return $prefix === '' && $suffix === '' ? $html : implode('', [$prefix, $html, $suffix]);
        }
        $parts = [$prefix];
        $position = 0;
        foreach ($table['holes'] as [$offset, $length, $replacement]) {
            $parts[] = substr($html, $position, $offset - $position);
            $parts[] = $replacement;
            $position = $offset + $length;
        }
        $parts[] = substr($html, $position);
        $parts[] = $suffix;
        return implode('', $parts);
    }

    /** @param array{version: string, time: float|int, html: string, holes: array<int, list<array{int, int, string}>>} $entry */
    private function storeEntry(string $key, array $entry): bool
    {
        $temporary = null;
        try {
            $dir = $this->cacheDir . '/scoreboard_tables';
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException('Cannot create scoreboard table directory.');
            }
            $temporary = $dir . '/' . $key . '_' . bin2hex(random_bytes(8)) . '.tmp';
            $metadata = $entry;
            unset($metadata['html']);
            $metadata['length'] = strlen($entry['html']);
            $contents = json_encode($metadata, JSON_THROW_ON_ERROR) . "\n" . $entry['html'];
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
     * @return array{version: string, time: float|int, html: string, holes: array<mixed>}|false|null
     */
    private function load(string $key): array|false|null
    {
        $file = $this->cacheDir . '/scoreboard_tables/' . $key . '.cache';
        if (!is_file($file)) {
            return null;
        }
        $handle = null;
        try {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                throw new \RuntimeException('Cannot open scoreboard table.');
            }
            $header = fgets($handle);
            $entry = $header === false ? null : json_decode($header, true, 512, JSON_THROW_ON_ERROR);
            $html = stream_get_contents($handle);
            if (!is_array($entry) || !is_string($entry['version'] ?? null) ||
                (!is_float($entry['time'] ?? null) && !is_int($entry['time'] ?? null)) ||
                !is_array($entry['holes'] ?? null) || $html === false || strlen($html) !== ($entry['length'] ?? null)) {
                throw new \RuntimeException('Invalid scoreboard table.');
            }
            $entry['html'] = $html;
            return $entry;
        } catch (\Throwable $e) {
            $this->logFailure($e->getMessage());
            return false;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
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
