<?php declare(strict_types=1);

namespace App\Twig;

use App\Entity\BaseApiEntity;
use App\Entity\Contest;
use App\Entity\ContestProblem;
use App\Entity\ExternalJudgement;
use App\Entity\ExternalRun;
use App\Entity\ExternalSourceWarning;
use App\Entity\HasExternalIdInterface;
use App\Entity\Judging;
use App\Entity\JudgingRun;
use App\Entity\Problem;
use App\Entity\Submission;
use App\Entity\SubmissionFile;
use App\Entity\Team;
use App\Entity\Testcase;
use App\Service\AwardService;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use App\Service\SubmissionService;
use App\Utils\Utils;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Exception\MissingResourceException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment;
use Twig\Extra\Markdown\MarkdownRuntime;

class TwigExtension
{
    public function __construct(
        protected readonly DOMJudgeService $dj,
        protected readonly ConfigurationService $config,
        protected readonly Environment $twig,
        protected readonly EntityManagerInterface $em,
        protected readonly SubmissionService $submissionService,
        protected readonly EventLogService $eventLogService,
        protected readonly AwardService $awards,
        protected readonly TokenStorageInterface $tokenStorage,
        protected readonly AuthorizationCheckerInterface $authorizationChecker,
        protected readonly RouterInterface $router,
        protected readonly SerializerInterface $serializer,
        #[Autowire('%kernel.project_dir%')]
        protected readonly string $projectDir,
    ) {}

    /** Return a mask label if the time is outside the contest, or null when it is inside. */
    private function maybeMaskDatetime(Contest $contest, float $relativeTime): ?string
    {
        if ($relativeTime < 0) {
            return "Before contest";
        }
        if ($relativeTime > $contest->getContestTime($contest->getEndtime())) {
            // The case where it would be exactly at EndTime is important to display
            return "After contest";
        }
        return null;
    }

    #[AsTwigFilter('base64')]
    public function base64Encode(string $string): string
    {
        return base64_encode($string);
    }

    #[AsTwigFilter('base64_decode')]
    public function base64Decode(string $string): string
    {
        return base64_decode($string);
    }

    #[AsTwigFilter('convertUnprintableChars')]
    public function convertUnprintableChars(string $input): string
    {
        $translationChars = ["\x7F" => "\u{2421}"]; // DEL (0x7F) -> ␡
        for ($i = 0; $i <= 0x1F; $i++) {
            if ($i === 0xA) {
                continue; // Skip newline as we can & do show that
            }
            $translationChars[chr($i)] = mb_chr(0x2400 + $i, 'UTF-8');
        }
        return strtr($input, $translationChars);
    }

    #[AsTwigFilter('printtimediff')]
    public function printtimediff(?float $start, ?float $end = null): string
    {
        return Utils::printtimediff($start, $end);
    }

    #[AsTwigFilter('printelapsedminutes')]
    public function printelapsedminutes(float $start, float $end): string
    {
        $minutesElapsed = floor(($end - $start)/60);
        if ($minutesElapsed < 1) {
            return 'started less than 1 minute ago';
        } elseif ($minutesElapsed == 1) {
            return 'started 1 minute ago';
        } else {
            return 'started ' . $minutesElapsed . ' minutes ago';
        }
    }

    /**
     * Print a time formatted as specified. The format is according to date().
     * @param bool $maskOutsideContest When true and contest is given replace time with before/after.
     */
    #[AsTwigFilter('printtime')]
    public function printtime(string|float|null $datetime, ?string $format = null, ?Contest $contest = null, bool $maskOutsideContest = false): string
    {
        if ($datetime === null) {
            $datetime = Utils::now();
        }
        if ($contest !== null) {
            $relativeTime = $contest->getContestTime((float)$datetime);
            if ($maskOutsideContest && ($masked = $this->maybeMaskDatetime($contest, $relativeTime)) !== null) {
                return $masked;
            }
            if ($this->config->get('show_relative_time')) {
                $sign         = ($relativeTime < 0 ? -1 : 1);
                $relativeTime *= $sign;
                // We're not showing seconds, while the last minute before
                // contest start should show as "-0:01", so if there's a
                // nonzero amount of seconds before the contest, we have to
                // add a minute.
                $s            = $relativeTime % 60;
                $relativeTime = ($relativeTime - $s) / 60;
                if ($sign < 0 && $s > 0) {
                    $relativeTime++;
                }
                $m            = $relativeTime % 60;
                $relativeTime = ($relativeTime - $m) / 60;
                $h            = $relativeTime;
                if ($sign < 0) {
                    return sprintf("-%d:%02d", $h, $m);
                } else {
                    return sprintf("%d:%02d", $h, $m);
                }
            }
        }
        if ($format === null) {
            $format = $this->config->get('time_format');
        }
        return Utils::printtime($datetime, $format);
    }

    #[AsTwigFilter('printHumanTimeDiff')]
    public function printHumanTimeDiff(float|null $startTime = null, float|null $endTime = null): string
    {
        if ($startTime === null) {
            return '';
        }
        $suffix = '';
        if ($endTime === null) {
            $suffix = ' ago';
            $endTime = Utils::now();
        }
        $diff = $endTime - $startTime;

        if ($diff < 120) {
            return (int)($diff) . ' seconds' . $suffix;
        }
        $diff /= 60;
        if ($diff < 120) {
            return (int)($diff) . ' minutes' . $suffix;
        }
        $diff /= 60;
        if ($diff < 48) {
            return (int)($diff) . ' hours' . $suffix;
        }
        $diff /= 24;
        return (int)($diff) . ' days' . $suffix;
    }

    /**
     * Helper function to print a time in the default/configured format,
     * and a hover title attribute with the full datetime string.
     *
     * @param Contest|null $contest If given, print time relative to that contest start.
     * @param bool $maskOutsideContest When true and contest is given replace time with before/after.
     */
    #[AsTwigFilter('printtimeHover', isSafe: ['html'])]
    public function printtimeHover(string|float $datetime, ?Contest $contest = null, bool $maskOutsideContest = false): string
    {
        if ($maskOutsideContest && $contest !== null) {
            $masked = $this->maybeMaskDatetime($contest, $contest->getContestTime((float)$datetime));
            if ($masked !== null) {
                return $masked;
            }
        }
        return '<span title="' . Utils::printtime($datetime, 'Y-m-d H:i:s (T)') . '">' .
               $this->printtime($datetime, null, $contest) .
               '</span>';
    }

    #[AsTwigFilter('printLazyMode')]
    public static function printLazyMode(?int $val): string
    {
        switch ($val) {
            case false:
                return "-";
            case DOMJudgeService::EVAL_DEMAND:
                return "On demand";
            case DOMJudgeService::EVAL_FULL:
                return "No";
            case DOMJudgeService::EVAL_LAZY:
                return "Yes";
            default:
                return "Unknown mode $val";
        }
    }

    #[AsTwigFilter('printYesNo')]
    public static function printYesNo(bool $val): string
    {
        return $val ? 'Yes' : 'No';
    }

    #[AsTwigFunction('button', isSafe: ['html'])]
    public function button(
        string  $url,
        string  $text,
        string  $type = 'primary',
        ?string $icon = null,
        bool    $isAjaxModal = false,
        bool    $isPost = false
    ): string {
        if ($icon) {
            $icon = sprintf('<i class="fas fa-%s"></i>&nbsp;', $icon);
        }

        if ($isPost) {
            return sprintf(
                '<form action="%s" method="post" class="d-inline"><button type="submit" class="btn btn-%s" title="%s">%s%s</button></form>',
                $url,
                $type,
                $text,
                $icon,
                $text
            );
        }

        if ($isAjaxModal) {
            return sprintf('<a href="%s" class="btn btn-%s" title="%s" data-ajax-modal>%s%s</a>', $url, $type, $text,
                           $icon, $text);
        } else {
            return sprintf('<a href="%s" class="btn btn-%s" title="%s">%s%s</a>', $url, $type, $text, $icon, $text);
        }
    }

    #[AsTwigFilter('statusClass')]
    public static function statusClass(string $status): string
    {
        return match ($status) {
            'noconn' => 'text-muted',
            'crit' => 'text-danger',
            'warn' => 'text-warning',
            'ok' => 'text-success',
            default => '',
        };
    }

    #[AsTwigFilter('statusIcon', isSafe: ['html'])]
    public static function statusIcon(string $status): string
    {
        switch ($status) {
            case 'noconn':
                $icon = 'question';
                break;
            case 'crit':
                $icon = 'times';
                break;
            case 'warn':
                $icon = 'exclamation';
                break;
            case 'ok':
                $icon = 'check';
                break;
            default:
                return htmlspecialchars($status);
        }
        return sprintf('<i class="fas fa-%s-circle" aria-hidden="true"></i><span class="sr-only">%s</span>', $icon,
                       htmlspecialchars($status));
    }

    #[AsTwigFilter('countryFlag', isSafe: ['html'])]
    public function countryFlag(?string $alpha3CountryCode, bool $showFullname = false, bool $relative = false): string
    {
        if (empty($alpha3CountryCode)) {
            return '';
        }

        try {
            $countryAlpha2 = strtolower(Countries::getAlpha2Code($alpha3CountryCode));
        } catch (MissingResourceException) {
            return '';
        }
        $assetFunction  = $this->twig->getFunction('asset')->getCallable();
        $countryFlagUrl = call_user_func($assetFunction, sprintf('flags/4x3/%s.svg', $countryAlpha2));
        $countryFlagUrl = $this->relativePath($countryFlagUrl, $relative);

        $countryName    = Countries::getAlpha3Name($alpha3CountryCode);

        if ($showFullname) {
            return sprintf('<img src="%s" alt="" class="countryflag"> %s',
                           $countryFlagUrl, $countryName);
        }
        return sprintf('<img loading="lazy" src="%s" alt="%s" title="%s" class="countryflag">',
           $countryFlagUrl, $alpha3CountryCode, $countryName);
    }

    #[AsTwigFilter('affiliationLogo', isSafe: ['html'])]
    public function affiliationLogo(string $affiliationId, string $shortName, bool $relative = false): string
    {
        if ($asset = $this->dj->assetPath($affiliationId, 'affiliation')) {
            $assetFunction = $this->twig->getFunction('asset')->getCallable();
            $assetUrl      = call_user_func($assetFunction, $asset);
            $assetUrl      = $this->relativePath($assetUrl, $relative);
            return sprintf('<img src="%s" alt="%s" class="affiliation-logo">',
                           htmlspecialchars($assetUrl), htmlspecialchars($shortName));
        }

        return '';
    }

    /**
     * Testcase results per submission ID as fetched by prefetchTestcaseResults(), keyed by
     * whether they are the external results.
     *
     * @var array<int, array<int, list<array<string, mixed>>>>
     */
    private array $testcaseResults = [];

    /**
     * Fetch the testcase results for all given submissions in one go, so the testcaseResults
     * filter does not need to query per submission.
     *
     * @param iterable<Submission> $submissions
     */
    #[AsTwigFunction('prefetchTestcaseResults')]
    public function prefetchTestcaseResults(iterable $submissions, bool $showExternal = false): void
    {
        $this->testcaseResults[(int)$showExternal] =
            $this->submissionService->getTestcaseResults($submissions, $showExternal)
            + ($this->testcaseResults[(int)$showExternal] ?? []);
    }

    #[AsTwigFilter('testcaseResults', isSafe: ['html'])]
    public function testcaseResults(Submission $submission, ?bool $showExternal = false): string
    {
        $showExternal = (bool)$showExternal;
        if (!isset($this->testcaseResults[(int)$showExternal][$submission->getSubmitid()])) {
            $this->prefetchTestcaseResults([$submission], $showExternal);
        }
        $testcases = $this->testcaseResults[(int)$showExternal][$submission->getSubmitid()];

        /** @var Judging|ExternalJudgement|false $judging */
        $judging        = $showExternal ? $submission->getExternalJudgements()->first() : $submission->getJudgings()->first();
        $submissionDone = $judging && !empty($judging->getEndtime());

        $total = count($testcases);
        $separator = '<span class="tc-sep"></span>';
        $tcBar = '<span class="tc-bar">%s</span>';
        if ($total === 0) {
            return sprintf($tcBar, $separator);
        }

        $segments = '';
        $lastTypeSample = true;

        foreach ($testcases as $key => $testcase) {
            if ($testcase['sample'] != $lastTypeSample) {
                $segments       .= $separator;
                $lastTypeSample = $testcase['sample'];
            }

            $class       = $submissionDone ? 'tc-pending-done' : 'tc-pending';
            $resultLabel = 'pending';

            if ($testcase['runresult'] !== null) {
                if ($testcase['runresult'] === Judging::RESULT_CORRECT) {
                    $class       = 'tc-correct';
                    $resultLabel = 'correct';
                } else {
                    $resultSlug  = str_replace(' ', '-', $testcase['runresult']);
                    $class       = 'tc-incorrect tc-r-' . htmlspecialchars($resultSlug);
                    $resultLabel = $testcase['runresult'];
                }
            } elseif (array_key_exists('valid', $testcase) && !$testcase['valid']) {
                $class       = 'tc-invalid';
                $resultLabel = 'invalid';
            } elseif (array_key_exists('hostname', $testcase) && $testcase['hostname'] !== null) {
                $class       = 'tc-running';
                $resultLabel = 'running';
            }

            if (!empty($testcase['description'])) {
                $title = sprintf('Run %d: %s (%s)', $key + 1,
                                 htmlspecialchars($testcase['description']), $resultLabel);
            } else {
                $title = sprintf('Run %d: %s', $key + 1, $resultLabel);
            }

            $segments .= sprintf('<span class="tc-seg %s" title="%s"></span>', $class, $title);
        }
        if (!str_contains($segments, $separator)) {
            $segments .= $separator;
        }

        return sprintf($tcBar, $segments);
    }

    // TODO: this function shares a lot with the above one, unify them?
    /**
     * @param Testcase[] $testcases
     * @param array<int, JudgingRun>|null $judgingRunsByTestcaseId
     */
    #[AsTwigFilter('displayTestcaseResults', isSafe: ['html'])]
    public function displayTestcaseResults(
        array $testcases,
        bool $submissionDone,
        bool $isExternal = false,
        ?array $judgingRunsByTestcaseId = null,
    ): string {
        $results = '';
        $lastTypeSample = true;
        foreach ($testcases as $testcase) {
            if ($testcase->getSample() != $lastTypeSample) {
                $results        .= '<span class="tc-sep"></span>';
                $lastTypeSample = $testcase->getSample();
            }

            $class     = $submissionDone ? 'secondary' : 'primary';
            $text      = '?';
            $isCorrect = false;
            /** @var JudgingRun|ExternalRun|null $run */
            if ($isExternal) {
                $run = $testcase->getFirstExternalRun();
            } elseif ($judgingRunsByTestcaseId !== null) {
                $run = $judgingRunsByTestcaseId[$testcase->getTestcaseid()] ?? null;
            } else {
                $run = $testcase->getFirstJudgingRun();
            }
            if ($isExternal) {
                $runResult = $run?->getResult();
            } else {
                $runResult = $run?->getRunresult();
            }

            if ($run) {
                if ($runResult !== null) {
                    $text  = substr($runResult, 0, 1);
                    $class = 'danger';
                    if ($runResult === Judging::RESULT_CORRECT) {
                        $isCorrect = true;
                        $text      = '✓';
                        $class     = 'success';
                    }
                } elseif ($run->getJudgeTask()->getJudgehost() !== null) {
                    $text  = '↺';
                    $class = 'info';
                }
            }

            $titleElements = ["#" . $testcase->getRank()];
            if (!empty($testcase->getOrigInputFilename())) {
                $titleElements[] = "name: " . $testcase->getOrigInputFilename();
            }

            $description = $testcase->getDescription(true);
            if (!empty($description)) {
                $titleElements[] = "desc: " . $description;
            }

            if ($run && $runResult !== null) {
                $titleElements[] = sprintf('runtime: %ss', $run->getRuntime());
                $titleElements[] = sprintf('result: %s', $runResult);
            }
            $icon    = sprintf('<span class="badge text-bg-%s badge-testcase">%s</span>', $class, $text);
            $results .= sprintf('<a title="%s" href="#run-%d" %s>%s</a>',
                htmlspecialchars(join(', ', $titleElements)), $testcase->getRank(),
                                $isCorrect ? 'onclick="display_correctruns(true);"' : '', $icon);
        }

        return $results;
    }

    /**
     * Render a single testcase result as a badge (box).
     */
    #[AsTwigFilter('displayScoringTestcaseResult', isSafe: ['html'])]
    public function displayScoringTestcaseResult(?string $runResult, int $rank): string
    {
        $class = 'secondary';
        $text  = '?';
        if ($runResult !== null) {
            $text  = substr($runResult, 0, 1);
            $class = 'danger';
            if ($runResult === Judging::RESULT_CORRECT) {
                $text  = '✓';
                $class = 'success';
            }
        }

        return sprintf('<a href="#run-%d"><span class="badge text-bg-%s badge-testcase">%s</span></a>',
            $rank, $class, $text);
    }

    #[AsTwigFilter('printResult', isSafe: ['html'])]
    public function printResult(
        ?string $result,
        bool $valid = true,
        bool $jury = false,
    ): string {
        $result = strtolower($result ?? '');
        switch ($result) {
            case 'too-late':
                $style = 'sol_queued';
                break;
            /** @noinspection PhpMissingBreakStatementInspection */
            case '':
                $result = 'judging';
            // no break
            case 'judging':
            case 'queued':
            case 'pending':
            case 'aborted':
                if (!$jury) {
                    $result = 'pending';
                }
                $style = 'sol_queued';
                break;
            case 'internal':
                if (!$jury) {
                    $result = 'pending';
                    $style = 'sol_queued';
                } else {
                    $style = 'sol_internal';
                }
                break;
            case 'correct':
                $style = 'sol_correct';
                break;
            default:
                $style = 'sol_incorrect';
        }

        return sprintf('<span class="sol %s">%s</span>', $valid ? $style : 'disabled',
                       htmlspecialchars($result));
    }

    #[AsTwigFilter('printValidJuryResult', isSafe: ['html'])]
    public function printValidJuryResult(?string $result): string
    {
        return $this->printResult($result, true, true);
    }

    #[AsTwigFilter('printValidJurySubmissionResult', isSafe: ['html'])]
    public function printValidJurySubmissionResult(Submission $submission, bool $forDisplay = true): string
    {
        if ($submission->isImportError()) {
            $result = 'import-error';
            return $forDisplay ? $this->printValidJuryResult($result) : $result;
        }

        /** @var Judging|null $firstJudging */
        $firstJudging  = $submission->getJudgings()->first();
        $judgingResult = '';
        if ($firstJudging) {
            $judgingResult = $forDisplay
                ? $this->printValidJuryResult($firstJudging->getResult())
                : $firstJudging->getResult();
        }
        $output = $forDisplay ? '' : 'queued';
        if ($submission->getSubmittime() > $submission->getContest()->getEndtime()) {
            if ($forDisplay) {
                $output .= $this->printValidJuryResult('too-late');
            }
            if ($firstJudging && $firstJudging->getResult()) {
                if ($forDisplay) {
                    $output .= ' (' . $judgingResult . ')';
                } else {
                    $output = $judgingResult;
                }
            }
        } elseif (!$firstJudging || !$firstJudging->getResult()) {
            if ($firstJudging && $firstJudging->isStarted()) {
                $output = $forDisplay ? $this->printValidJuryResult('') : 'judging';
            } else {
                $output = $forDisplay ? $this->printValidJuryResult('queued') : 'queued';
            }
        } else {
            $output = $judgingResult;
        }

        if ($forDisplay && $submission->isStillBusy()) {
            $output .= ' (&hellip;)';
        }

        return $output;
    }

    #[AsTwigFilter('externalCcsUrl')]
    public function externalCcsUrl(Submission $submission): ?string
    {
        $extCcsUrl = $this->config->get('external_ccs_submission_url');
        if (!empty($extCcsUrl)) {
            return str_replace(['[contest]', '[id]'],
                [$submission->getContest()->getExternalid(), $submission->getExternalid()],
                $extCcsUrl);
        }

        return null;
    }

    /**
     * Prints the first file (and potentially the number of additional files).
     *
     * @param Collection<int, SubmissionFile> $files
     */
    #[AsTwigFilter('printFiles', isSafe: ['html'])]
    public function printFiles(Collection $files): string
    {
        $files = $files->toArray();
        if (empty($files)) {
            // Should not happen, but better do something reasonable here if it would.
            return "source code";
        }
        $firstFile = $files[0]->getFilename();
        if (count($files) == 1) {
            return sprintf('<span class="hostname">%s</span>', htmlspecialchars($firstFile));
        }
        return sprintf('<span class="filename">%s</span> (and %d more)',
                       htmlspecialchars($firstFile),
                       count($files) - 1
        );
    }

    /**
     * Formats a given hostname. If $full = true, then the full hostname will be printed,
     * else only the local part (for keeping tables readable)
     */
    #[AsTwigFilter('printHost', isSafe: ['html'])]
    public function printHost(?string $hostname, bool $full = false): string
    {
        if ($hostname === null) {
            return '<span class="nodata">hostname unset</span>';
        }
        // Shorten the hostname to first label, but not if it's an IP address.
        if (!$full && !preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $hostname)) {
            $expl     = explode('.', $hostname);
            $hostname = array_shift($expl);
        }

        return sprintf('<span class="hostname">%s</span>', htmlspecialchars($hostname));
    }

    /**
     * Extract the longest common prefix of all the provided strings.
     *
     * @param string[] $strings
     */
    private function getCommonPrefix(array $strings): string
    {
        $common_prefix = $strings[0];
        foreach ($strings as $string) {
            $len = strlen($string);
            while ($len > 0) {
                if (substr_compare($common_prefix, $string, 0, $len) == 0) {
                    break;
                }
                $len--;
            }
            if ($len == 0) {
                $common_prefix = "";
                break;
            }
            $common_prefix = substr($common_prefix, 0, $len);
        }
        return $common_prefix;
    }

    /**
     * Formats a list of given hostnames, extracting a common prefix and suffix.
     *
     * @param string[] $hostnames
     */
    #[AsTwigFilter('printHosts', isSafe: ['html'])]
    public function printHosts(array $hostnames): string
    {
        if (empty($hostnames)) {
            return "";
        }

        $local_parts = [];
        foreach ($hostnames as $hostname) {
            // Shorten the hostname to first label, but not if it's an IP address.
            if (!preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $hostname)) {
                $expl     = explode('.', $hostname);
                $hostname = array_shift($expl);
            }
            $local_parts[] = $hostname;
        }
        // Hostnames in different domains can share their first label, so only deduplicate
        // after shortening: duplicates here would be printed twice below.
        $local_parts = array_values(array_unique($local_parts));

        if (count($local_parts) == 1) {
            return $this->printHost($local_parts[0]);
        }

        // Extract the longest common prefix.
        $common_prefix = $this->getCommonPrefix($local_parts);
        $prefix_len = strlen($common_prefix);

        // Extract the longest common suffix, clipped so it cannot overlap the common prefix:
        // for e.g. ["abab", "ab"] both would otherwise be the entire shortest string, which
        // would print that string twice and lose the parts in between.
        $reversed = array_map(strrev(...), $local_parts);
        $common_suffix = strrev($this->getCommonPrefix($reversed));
        $shortest_len = min(array_map(strlen(...), $local_parts));
        $suffix_len = min(strlen($common_suffix), $shortest_len - $prefix_len);
        $common_suffix = $suffix_len > 0 ? substr($common_suffix, -$suffix_len) : "";

        // Extract the list of remaining parts. This list may contain empty values.
        $middle_parts = array_map(fn($host) => substr($host, $prefix_len, strlen($host) - $prefix_len - $suffix_len), $local_parts);
        // Usually the middle parts contain numbers, so use natural sort for them.
        usort($middle_parts, strnatcmp(...));

        if (empty($common_prefix) && empty($common_suffix)) {
            // No common prefix nor suffix: list all the names without "{}".
            return implode(", ", array_map($this->printHost(...), $local_parts));
        } else {
            $hosts = $common_prefix . "{" . implode(",", $middle_parts) . "}" . $common_suffix;
            return $this->printHost($hosts, true);
        }
    }

    #[AsTwigFilter('lineCount')]
    public function lineCount(string $input): int
    {
        return mb_substr_count($input, "\n");
    }

    #[AsTwigFilter('interactiveLog', isSafe: ['html'])]
    public function interactiveLog(string $log, bool $forTeam = false): string
    {
        $truncated  = '/\[output display truncated after \d* B\]$/';
        $matches    = [];
        $truncation = "";
        if (preg_match($truncated, $log, $matches)) {
            $truncation = $matches[0];
            $log        = preg_replace($truncated, "", $log);
            $log        = rtrim($log);
        }
        if ($forTeam) {
            $header = "<table><tr><th>jury</th><th>your submission<th></tr>\n";
        } else {
            $header = "<table><tr><th>time</th><th>validator</th><th>submission<th></tr>\n";
        }
        $body = "";
        $idx  = 0;
        while ($idx < strlen($log)) {
            $slashPos = strpos($log, "/", $idx);
            if ($slashPos === false) {
                break;
            }
            $time     = substr($log, $idx + 1, $slashPos - $idx - 1);
            $idx      = $slashPos + 1;
            $closePos = strpos($log, "]", $idx);
            if ($closePos === false) {
                break;
            }
            $lenStr = substr($log, $idx, $closePos - $idx);
            $len    = (int)$lenStr;
            $idx    = $closePos + 1;
            if ($idx >= strlen($log)) {
                break;
            }
            $is_validator = $log[$idx] == '>' || $log[$idx] == ']';
            if ($log[$idx] == ']' || $log[$idx] == '[') {
                $content = '<td style="font-style:italic; color: dimgrey;">EOF from program</td>';
                // An EOF marker consists of the header and the direction character only.
                $idx++;
            } else {
                $content = substr($log, $idx + 3, $len);
                if ($content === '') {
                    // Nothing left: the log was cut off right after this header.
                    break;
                }
                $content = htmlspecialchars($content);
                $content = '<td class="output_text">'
                    . str_replace("\n", "\u{21B5}<br/>", $content)
                    . '</td>';
                // Skip the direction character, the ": " separator, the message and its newline.
                $idx += $len + 4;
            }
            $team      = $is_validator ? '<td></td>' : $content;
            $validator = $is_validator ? $content : '<td></td>';
            $time      = htmlspecialchars($time);
            $body      .= "<tr>" . ($forTeam ? "" : "<td>$time</td>")
                          . $validator
                          . $team
                          . "</tr>\n";
        }
        return $header . $body . "</table>" . $truncation;
    }

    /**
     * @param array{output_run: string, output_reference: string} $runOutput
     */
    #[AsTwigFilter('runDiff', isSafe: ['html'])]
    public function runDiff(array $runOutput): string
    {
        // TODO: can be improved using diffposition.txt
        // FIXME: only show when diffposition.txt is set?
        // FIXME: cut off after XXX lines
        $lines_team = preg_split('/\n/', trim($this->convertUnprintableChars($runOutput['output_run'])));
        $lines_ref  = preg_split('/\n/', trim($runOutput['output_reference']));

        $diffs    = [];
        $firstErr = PHP_INT_MAX;
        $lastErr  = -1;
        // Walk over the lines of the longest output: a line missing from the other output is a
        // difference too, and treating it as an empty line shows it as fully added or removed.
        $n        = max(count($lines_team), count($lines_ref));
        for ($i = 0; $i < $n; $i++) {
            $lcs = Utils::computeLcsDiff($lines_team[$i] ?? '', $lines_ref[$i] ?? '');
            if ($lcs[0] === true) {
                $firstErr = min($firstErr, $i);
                $lastErr  = max($lastErr, $i);
            }
            $diffs[] = $lcs[1];
        }
        if ($lastErr === -1) {
            // Both outputs are identical line by line, so there is no difference to center the
            // displayed window on. Show everything instead of an empty table.
            $firstErr = 0;
            $lastErr  = count($diffs) - 1;
        }
        $contextLines = 5;
        $firstErr     -= $contextLines;
        $lastErr      += $contextLines;
        $firstErr     = max(0, $firstErr);
        $lastErr      = min(count($diffs) - 1, $lastErr);
        $result       = "<br/>\n<table class=\"lcsdiff output_text\">\n";
        if ($firstErr > 0) {
            $result .= "<tr><td class=\"linenr\">[...]</td><td></td></tr>\n";
        }
        for ($i = $firstErr; $i <= $lastErr; $i++) {
            $result .= "<tr><td class=\"linenr\">" . ($i + 1) . "</td><td>" . $diffs[$i] . "</td></tr>";
        }
        if ($lastErr < count($diffs) - 1) {
            $result .= "<tr><td class=\"linenr\">[...]</td><td></td></tr>\n";
        }
        $result .= "</table>\n";

        return $result;
    }

    /**
     * Output a (optionally readonly) code editor for the given submission file.
     * @param string|null $language Editor language to use
     * @param bool $editable Whether to allow editing
     * @param string $elementToUpdate HTML element to update when input changes
     * @param string|null $filename If $language is null, filename to use to determine language
     */
    #[AsTwigFilter('codeEditor', isSafe: ['html'])]
    public function codeEditor(
        string  $code,
        string  $index,
        ?string $language = null,
        bool    $editable = false,
        string  $elementToUpdate = '',
        ?string $filename = null
    ): string {
        $editor = <<<HTML
<div class="editor" id="__EDITOR__"></div>
<script>
$(function() {
    require(['vs/editor/editor.main'], function () {
        const element = document.getElementById('__EDITOR__');
        const content = %s;
        const filePath = %s;
        const uri = filePath ? monaco.Uri.file(filePath) : monaco.Uri.parse("editor-__EDITOR__");
        const model = monaco.editor.createModel(content, undefined, uri);

        const editor = monaco.editor.create(element, {
            scrollbar: {
                alwaysConsumeMouseWheel: false,
                vertical: 'auto',
                horizontal: 'auto'
            },
            scrollBeyondLastLine: false,
            automaticLayout: true,
            readOnly: %s,
            theme: getCurrentEditorTheme(),
        });
        editor.setModel(model);
        %s
        %s
    });
});
</script>
HTML;
        $rank   = $index;
        $id     = sprintf('editor%s', $rank);
        $source = Utils::reencodeUtf8($code);
        if ($elementToUpdate) {
            $extraForEdit = <<<JS
editor.getModel().onDidChangeContent(() => {
    const newValue = editor.getValue();
    const textarea = document.getElementById("$elementToUpdate");
    textarea.value = newValue;
});
JS;
        } else {
            $extraForEdit = '';
        }

        if ($language !== null) {
            $mode = <<<JS
model.setLanguage("$language");
JS;
        } else {
            $mode = '';
        }

        $jsonContext = ['json_encode_options' => JSON_HEX_TAG | JSON_HEX_AMP];

        return str_replace('__EDITOR__', $id,
                           sprintf(
                            $editor,
                            $this->serializer->serialize($source, 'json', $jsonContext),
                            $this->serializer->serialize($filename, 'json', $jsonContext),
                            $editable ? 'false' : 'true',
                            $mode,
                            $extraForEdit
        ));
    }

    /** @param array<int, array{
     *      rank: int,
     *      filename: string,
     *      source: string,
     *      renamedFrom?: string
     * }> $files */
    #[AsTwigFunction('showDiff', isSafe: ['html'])]
    public function showDiff(string $editorId, string $diffId, string $submissionId, string $filename, array $files): string
    {
        $editor = <<<HTML
<div class="editor" id="$diffId"></div>
<script>
$(function() {
    const editorId = '%s';
    const diffId = '%s';
    const submissionId = %s;
    const models = %s;
    require(['vs/editor/editor.main'], () => {
        initDiffEditorTab(editorId, diffId, submissionId, models);
    });
});
</script>
HTML;

        $jsonContext = ['json_encode_options' => JSON_HEX_TAG | JSON_HEX_AMP];

        return sprintf(
            $editor,
            $editorId,
            $diffId,
            $this->serializer->serialize($submissionId, 'json', $jsonContext),
            $this->serializer->serialize($files, 'json', $jsonContext),
        );
    }

    #[AsTwigFilter('printContestStart')]
    public function printContestStart(Contest $contest): string
    {
        $res = "scheduled to start ";
        if (!$contest->getStarttimeEnabled()) {
            $res = "start delayed, was scheduled ";
        }
        if ($this->printtime(Utils::now(), 'Ymd') == $this->printtime($contest->getStarttime(false), 'Ymd')) {
            // Today
            $res .= "at " . $this->printtime($contest->getStarttime(false));
        } else {
            // Print full date
            $res .= "on " . $this->printtime($contest->getStarttime(false), 'D d M Y H:i:s T');
        }
        return $res;
    }

    /**
     * @return string[]
     */
    #[AsTwigFunction('customAssetFiles')]
    public function customAssetFiles(string $type): array
    {
        if (in_array($type, ['css', 'js'])) {
            return $this->dj->getAssetFiles("$type/custom", [$type]);
        }

        return [];
    }

    /**
     * Print the relative time in h:mm:ss[.uuuuuu] format.
     */
    #[AsTwigFilter('printTimeRelative')]
    public function printTimeRelative(float $relativeTime, bool $useMicroseconds = false): string
    {
        $sign         = $relativeTime < 0 ? '-' : '';
        $relativeTime = abs($relativeTime);
        $fracString   = '';

        if ($useMicroseconds) {
            $fracString   = explode('.', sprintf('%.6f', $relativeTime))[1];
            $relativeTime = (int)floor($relativeTime);
        } else {
            // For negative times we still want to floor, but we've
            // already removed the sign, so take ceil() if negative.
            $relativeTime = (int)($sign == '-' ? ceil($relativeTime) : floor($relativeTime));
        }

        $h            = (int)floor($relativeTime / 3600);
        $relativeTime %= 3600;

        $m            = (int)floor($relativeTime / 60);
        $relativeTime %= 60;

        $s = (int)$relativeTime;

        if ($useMicroseconds) {
            $s .= '.' . $fracString;
        }

        return sprintf($sign . '%01d:%02d:%02d' . $fracString, $h, $m, $s);
    }

    /**
     * Display the scoretime for the given time.
     */
    #[AsTwigFilter('scoreTime')]
    public function scoreTime(string|float $time): int
    {
        return Utils::scoretime($time, (bool)$this->config->get('score_in_seconds'));
    }

    #[AsTwigFunction('calculatePenaltyTime')]
    public function calculatePenaltyTime(int $penaltyTime, bool $solved, int $num_submissions): int
    {
        return Utils::calcPenaltyTime($solved, $num_submissions, $penaltyTime,
                                      (bool)$this->config->get('score_in_seconds'));
    }

    /**
     * Print the given description, collapsing it by default if it is too big.
     */
    #[AsTwigFilter('descriptionExpand', isSafe: ['html'])]
    public function descriptionExpand(?string $description = null): string
    {
        if ($description == null) {
            return '';
        }
        // Escape every line on its own: the newlines are deliberately turned into <br>,
        // but nothing else in the description may end up as markup. The data-attributes
        // below are assigned to innerHTML by toggleExpand(), so they carry the same
        // already-escaped content.
        $descriptionLines = array_map(htmlspecialchars(...), explode("\n", $description));
        if (count($descriptionLines) <= 3) {
            return implode('<br>', $descriptionLines);
        } else {
            $default         = implode('<br>', array_slice($descriptionLines, 0, 3));
            $defaultEscaped  = htmlspecialchars($default);
            $expandedEscaped = htmlspecialchars(implode('<br>', $descriptionLines));
            return <<<EOF
<span>
    <span data-expanded="$expandedEscaped" data-collapsed="$defaultEscaped">
    $default
    </span>
    <br/>
    <a href="javascript:;" onclick="toggleExpand(event)">[expand]</a>
</span>
EOF;
        }
    }

    #[AsTwigFunction('shadowMode')]
    public function shadowMode(): bool
    {
        return $this->dj->shadowMode();
    }

    #[AsTwigFilter('wrapUnquoted')]
    public function wrapUnquoted(string $text, int $width = 75, string $quote = '>'): string
    {
        return Utils::wrapUnquoted($text, $width, $quote);
    }

    #[AsTwigFilter('hexColorToRGBA')]
    public function hexColorToRGBA(string $text, float $opacity = 1): string
    {
        $col = Utils::convertToHex($text);
        if (is_null($col)) {
            return $text;
        }

        [$red, $green, $blue] = Utils::parseHexColor($col);

        return sprintf('rgba(%d,%d,%d,%s)', $red, $green, $blue, $opacity);
    }

    #[AsTwigFilter('tsvField')]
    public function toTsvField(string $field): string
    {
        return Utils::toTsvField($field);
    }

    #[AsTwigFilter('fileTypeIcon')]
    public function fileTypeIcon(string $type): string
    {
        $iconName = match ($type) {
            'pdf' => 'pdf',
            'txt' => 'alt',
            default => 'code',
        };

        return 'fas fa-file-' . $iconName;
    }

    #[AsTwigFilter('problemBadge', isSafe: ['html'])]
    public function problemBadge(?ContestProblem $problem, bool $grayedOut = false): string
    {
        return sprintf(
            '<span class="badge problem-badge" style="%s"><span>%s</span></span>',
            $this->problemBadgeStyle($problem, $grayedOut),
            htmlspecialchars($problem?->getShortname() ?? '?')
        );
    }

    /**
     * The CSS declarations that give a badge the colour of the given problem.
     */
    #[AsTwigFilter('problemBadgeStyle')]
    public function problemBadgeStyle(?ContestProblem $problem, bool $grayedOut = false): string
    {
        [$background, $foreground, $border] = $this->problemBadgeColours($problem, $grayedOut);
        return sprintf('background-color: %s; border: 1px solid %s; color: %s;', $background, $border, $foreground);
    }

    /**
     * The colours of a problem badge as CSS custom properties, for stylesheets that draw
     * the badge themselves.
     */
    #[AsTwigFilter('problemBadgeVars')]
    public function problemBadgeVars(?ContestProblem $problem, bool $grayedOut = false): string
    {
        [$background, $foreground, $border] = $this->problemBadgeColours($problem, $grayedOut);
        return sprintf('--badge-bg: %s; --badge-border: %s; --badge-fg: %s;', $background, $border, $foreground);
    }

    /**
     * @return array{string, string, string} background, foreground and border colour
     */
    private function problemBadgeColours(?ContestProblem $problem, bool $grayedOut): array
    {
        $rgb = Utils::convertToHex($problem?->getColor() ?? '#ffffff');
        if ($grayedOut || empty($rgb)) {
            $rgb = Utils::convertToHex('whitesmoke');
        }

        [$foreground, $border] = Utils::hexToForegroundAndBorder($rgb);

        if ($grayedOut) {
            $foreground = 'silver';
            $border = 'linen';
        }
        return [$rgb, $foreground, $border];
    }

    #[AsTwigFilter('problemBadgeForContest', isSafe: ['html'])]
    public function problemBadgeForContest(Problem $problem, ?Contest $contest = null): string
    {
        $contest ??= $this->dj->getCurrentContest();
        $contestProblem = $contest?->getContestProblem($problem);
        return $contestProblem === null ? '' : $this->problemBadge($contestProblem);
    }

    #[AsTwigFilter('printMetadata', isSafe: ['html'])]
    public function printMetadata(?string $metadata): string
    {
        if ($metadata === null) {
            return '';
        }
        $metadata = Utils::parseMetadata($metadata);
        $result = '<span style="display:inline; margin-left: 5px;">';

        if (isset($metadata['cpu-time']) || isset($metadata['wall-time'])) {
            $result .= '<i class="fas fa-stopwatch" title="runtime"></i> ';
        }

        if (isset($metadata['cpu-time'])) {
            $result .= htmlspecialchars($metadata['cpu-time']) . 's CPU, ';
        }
        if (isset($metadata['wall-time'])) {
            $result .= htmlspecialchars($metadata['wall-time']) . 's wall, ';
        }
        if (isset($metadata['memory-bytes'])) {
            $result .= '<i class="fas fa-memory" title="RAM"></i> '
                . Utils::printsize((int)($metadata['memory-bytes'])) . ', ';
        }
        if (isset($metadata['exitcode'])) {
            $result .= '<i class="far fa-question-circle" title="exit-status"></i> '
                . 'exit-code: ' . htmlspecialchars($metadata['exitcode']);
        }
        if (isset($metadata['signal'])) {
            $result .= ' signal: ' . htmlspecialchars($metadata['signal']);
        }
        $result .= '</span>';
        return $result;
    }

    #[AsTwigFilter('printWarningContent', isSafe: ['html'])]
    public function printWarningContent(ExternalSourceWarning $warning): string
    {
        switch ($warning->getType()) {
            case ExternalSourceWarning::TYPE_UNSUPORTED_ACTION:
                $action = htmlspecialchars((string)$warning->getContent()['action']);
                return "Action $action not supported for this entity type";
            case ExternalSourceWarning::TYPE_DATA_MISMATCH:
                $rows = [];
                $null = '&lt;null&gt;';
                foreach ($warning->getContent()['diff'] as $field => $diff) {
                    $fieldEscaped = htmlspecialchars((string)$field);
                    $tdField    = "<td><code>$fieldEscaped</code></td>";
                    $tdUs       = sprintf(
                        '<td><code>%s</code></td>',
                        isset($diff['us']) ? htmlspecialchars((string)$diff['us']) : $null
                    );
                    $tdExternal = sprintf(
                        '<td><code>%s</code></td>',
                        isset($diff['external']) ? htmlspecialchars((string)$diff['external']) : $null
                    );
                    $rows[]     = "<tr>{$tdField}{$tdUs}{$tdExternal}</tr>";
                }

                $header  = <<<'EOF'
<thead>
<tr>
<th style="width: 20%;">Field</th>
<th style="width: 40%;">Our value</th>
<th style="width: 40%;">External value</th>
</tr>
</thead>
EOF;
                $rowData = implode('', $rows);

                return "<table class='table table-sm table-striped'>$header<tbody>$rowData</tbody></table>";
            case ExternalSourceWarning::TYPE_DEPENDENCY_MISSING:
                $rows = [];
                foreach ($warning->getContent()['dependencies'] as $dependency) {
                    $type   = htmlspecialchars((string)$dependency['type']);
                    $id     = htmlspecialchars((string)$dependency['id']);
                    $rows[] = "<tr><td>$type</td><td>$id</td></tr>";
                }
                $header  = <<<'EOF'
<thead>
<tr>
<th style="width: 20%;">Type</th>
<th style="width: 80%;">ID</th>
</tr>
</thead>
EOF;
                $rowData = implode('', $rows);

                return "<table class='table table-sm table-striped'>$header<tbody>$rowData</tbody></table>";
            case ExternalSourceWarning::TYPE_ENTITY_NOT_FOUND:
            case ExternalSourceWarning::TYPE_ENTITY_SHOULD_NOT_EXIST:
                return '';
            case ExternalSourceWarning::TYPE_SUBMISSION_ERROR:
                return htmlspecialchars((string)$warning->getContent()['message']);
        }

        return '';
    }

    /**
     * Get the entity ID badge to display for the given entity.
     */
    #[AsTwigFilter('entityIdBadge', isSafe: ['html'])]
    public function entityIdBadge(BaseApiEntity&HasExternalIdInterface $entity): string
    {
        $data = ['externalId' => $entity->getExternalid()];

        if ($entity instanceof Team) {
            $data['label'] = $entity->getLabel();
        }

        return $this->twig->render('jury/entity_id_badge.html.twig', $data);
    }

    /**
     * @param array<array{data: array<string, array{value: string, sortvalue?: string, title?: string, cssclass?: string}>,
     *                    link: string,
     *                    actions?: array{icon: string, title: string, link: string, ajaxModal?: bool},
     *                    cssclass?: string
     *        }> $tableData
     */
    #[AsTwigFilter('numTableActions')]
    public function numTableActions(array $tableData): int
    {
        $maxNumActions = 0;
        foreach ($tableData as $item) {
            $maxNumActions = max($maxNumActions, count($item['actions'] ?? []));
        }
        return $maxNumActions;
    }

    #[AsTwigFilter('extensionToMime')]
    public function extensionToMime(string $extension): string
    {
        return DOMJudgeService::EXTENSION_TO_MIMETYPE[$extension];
    }

    /**
     * Extract all LaTeX code from the given string, sanitize the markdown and
     * inject the original LaTeX code back so MathJax can render it.
     */
    #[AsTwigFilter('domjudgeMarkdownToHtml', isSafe: ['html'])]
    public function domjudgeMarkdownToHTML(string $markdown): string
    {
        $latexPlaceholder = Uuid::uuid4()->toString();
        while (str_contains($markdown, $latexPlaceholder)) {
            $latexPlaceholder = Uuid::uuid4()->toString();
        }

        /** @var array<string> $latexFound */
        $latexFound = [];
        $markdown = preg_replace_callback(
            '/(\$[\s\S]*?\$)/',
            function (array $matches) use ($latexPlaceholder, &$latexFound): string {
                // Store and replace matches
                $latexFound[] = $matches[1];
                return $latexPlaceholder;
            },
            $markdown
        );

        /** @var MarkdownRuntime $runtime */
        $runtime = $this->twig->getRuntime(MarkdownRuntime::class);
        $markdown = (string)$runtime->convert($markdown);

        return preg_replace_callback(
            "/$latexPlaceholder/",
            // If the conversion repeated a placeholder (e.g. reused link reference definitions),
            // $latexFound may be exhausted before all placeholders are replaced.
            function () use (&$latexFound): string {
                return array_shift($latexFound) ?? '';
            },
            $markdown
        );
    }

    #[AsTwigFilter('relativePath')]
    public function relativePath(string $path, bool $relative = true): string
    {
        if (!$relative) {
            return $path;
        }

        // When generating a static scoreboard ZIP, asset paths are prefixed with a temporary base path
        // so getScoreboardZip() can detect them and package them into the archive.
        // Keep them untouched here; getScoreboardZip() will strip the prefix to make them relative.
        if (str_starts_with($path, DOMJudgeService::SCOREBOARD_ZIP_BASE_PATH . '/')) {
            return $path;
        }

        return UrlGenerator::getRelativePath(
            $this->router->getContext()->getBaseUrl()
            . $this->router->getContext()->getPathInfo(), $path);
    }
}
