<?php declare(strict_types=1);

namespace App\Controller\Jury;

use App\Attribute\ReleaseSessionLock;
use App\Controller\BaseController;
use App\Entity\Contest;
use App\Entity\ContestProblem;
use App\Entity\Judging;
use App\Entity\Language;
use App\Entity\Problem;
use App\Entity\Submission;
use App\Entity\Team;
use App\Entity\TeamAffiliation;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use App\Service\ScoreboardService;
use App\Utils\CcsApiVersion;
use App\Utils\Utils;
use Composer\InstalledVersions;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(path: '/jury')]
class JuryMiscController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        DOMJudgeService $dj,
        protected readonly ConfigurationService $config,
        protected readonly EventLogService $eventLogService,
        protected readonly RequestStack $requestStack,
        KernelInterface $kernel,
    ) {
        parent::__construct($em, $eventLogService, $dj, $kernel);
    }

    #[IsGranted(new Expression("is_granted('ROLE_JURY') or is_granted('ROLE_BALLOON') or is_granted('ROLE_CLARIFICATION_RW')"))]
    #[Route(path: '', name: 'jury_index')]
    public function indexAction(): Response
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            $innodbSnapshotIsolation = $this->em->getConnection()->executeQuery('SHOW VARIABLES LIKE "innodb_snapshot_isolation"')->fetchAssociative();
            if ($innodbSnapshotIsolation && $innodbSnapshotIsolation['Value'] === 'ON') {
                $this->addFlash('danger', 'InnoDB snapshot isolation is enabled. Set --innodb_snapshot_isolation=OFF in your MariaDB configuration. See https://github.com/DOMjudge/domjudge/issues/2848 for more information.');
            }
        }

        $newestVersion = $this->dj->checkNewVersion();
        if ($newestVersion) {
            $this->addFlash('info', 'New release ' . $newestVersion . ' available at: https://www.domjudge.org/download.');
        }

        /** @var CcsApiVersion $ccsApiVersion */
        $ccsApiVersion = $this->config->get('ccs_api_version');

        return $this->render('jury/index.html.twig', [
            'adminer_enabled' => $this->config->get('adminer_enabled'),
            'CCS_SPEC_API_URL' => $ccsApiVersion->getCcsSpecsApiUrl(),
        ]);
    }

    #[IsGranted(new Expression("is_granted('ROLE_JURY') or is_granted('ROLE_BALLOON')"))]
    #[Route(path: '/updates', name: 'jury_ajax_updates', methods: ['GET'])]
    #[ReleaseSessionLock]
    public function updatesAction(): JsonResponse
    {
        return $this->json($this->dj->getUpdates());
    }

    #[IsGranted(new Expression("is_granted('ROLE_JURY') or is_granted('ROLE_BALLOON')"))]
    #[Route(path: '/ajax/{datatype}', name: 'jury_ajax_data', methods: ['GET'])]
    public function ajaxDataAction(Request $request, string $datatype): JsonResponse
    {
        $q  = $request->query->get('q');
        $qb = $this->em->createQueryBuilder();

        if ($datatype === 'affiliations') {
            $affiliations = $qb->from(TeamAffiliation::class, 'a')
                ->select('a.externalid', 'a.name', 'a.shortname')
                ->where($qb->expr()->like('a.name', '?1'))
                ->orWhere($qb->expr()->like('a.shortname', '?1'))
                ->orWhere($qb->expr()->eq('a.affilid', '?2'))
                ->orderBy('a.name', 'ASC')
                ->getQuery()->setParameter(1, '%' . $q . '%')
                ->setParameter(2, $q)
                ->getResult();

            $results = array_map(function (array $affiliation) {
                $displayname = $affiliation['name'] . " (" . $affiliation['externalid'] . ")";
                return [
                    'id' => $affiliation['externalid'],
                    'text' => $displayname,
                ];
            }, $affiliations);
        } elseif ($datatype === 'locations') {
            $locations = $qb->from(Team::class, 'a')
                ->select('DISTINCT a.location')
                ->where($qb->expr()->like('a.location', '?1'))
                ->orderBy('a.location', 'ASC')
                ->getQuery()->setParameter(1, '%' . $q . '%')
                ->getResult();

            $results = array_map(fn(array $location): array => [
                'id' => $location['location'],
                'text' => $location['location']
            ], $locations);
        } elseif (!$this->isGranted('ROLE_JURY')) {
            throw new AccessDeniedHttpException('Permission denied');
        } elseif ($datatype === 'problems') {
            $problems = $qb->from(Problem::class, 'p')
                ->select('p.externalid', 'p.name')
                ->where($qb->expr()->like('p.name', '?1'))
                ->orWhere($qb->expr()->eq('p.probid', '?2'))
                ->orderBy('p.name', 'ASC')
                ->getQuery()->setParameter(1, '%' . $q . '%')
                ->setParameter(2, $q)
                ->getResult();

            $results = array_map(function (array $problem) {
                $displayname = $problem['name'] . " (" . $problem['externalid'] . ")";
                return [
                    'id' => $problem['externalid'],
                    'text' => $displayname,
                ];
            }, $problems);
        } elseif ($datatype === 'teams') {
            $teams = $qb->from(Team::class, 't')
                ->select('t.externalid', 't.display_name', 't.name', 'COALESCE(t.display_name, t.name) AS order')
                ->where($qb->expr()->like('t.name', '?1'))
                ->orWhere($qb->expr()->like('t.display_name', '?1'))
                ->orWhere($qb->expr()->eq('t.teamid', '?2'))
                ->orderBy('order', 'ASC')
                ->getQuery()->setParameter(1, '%' . $q . '%')
                ->setParameter(2, $q)
                ->getResult();

            $results = array_map(function (array $team) {
                $displayname = ($team['display_name'] ?? $team['name']) . " (" . $team['externalid'] . ")";
                return [
                    'id' => $team['externalid'],
                    'text' => $displayname,
                ];
            }, $teams);
        } elseif ($datatype === 'languages') {
            $languages = $qb->from(Language::class, 'l')
                ->select('l.externalid', 'l.name')
                ->where($qb->expr()->like('l.name', '?1'))
                ->orWhere($qb->expr()->eq('l.externalid', '?2'))
                ->orderBy('l.name', 'ASC')
                ->getQuery()->setParameter(1, '%' . $q . '%')
                ->setParameter(2, $q)
                ->getResult();

            $results = array_map(function (array $language) {
                $displayname = $language['name'] . " (" . $language['externalid'] . ")";
                return [
                    'id' => $language['externalid'],
                    'text' => $displayname,
                ];
            }, $languages);
        } elseif ($datatype === 'contests') {
            $query = $qb->from(Contest::class, 'c')
                ->select('c.externalid', 'c.name', 'c.shortname')
                ->where($qb->expr()->like('c.name', '?1'))
                ->orWhere($qb->expr()->like('c.shortname', '?1'))
                ->orWhere($qb->expr()->eq('c.cid', '?2'))
                ->orderBy('c.name', 'ASC');

            if ($request->query->get('public') !== null) {
                $query = $query->andWhere($qb->expr()->eq('c.public', '?3'));
            }
            $query = $query->getQuery()
                ->setParameter(1, '%' . $q . '%')
                ->setParameter(2, $q);
            if ($request->query->get('public') !== null) {
                $query = $query->setParameter(3, $request->query->get('public'));
            }
            $contests = $query->getResult();

            $results = array_map(function (array $contest) {
                $displayname = $contest['name'] . " (" . $contest['shortname'] . " - " . $contest['externalid'] . ")";
                return [
                    'id' => $contest['externalid'],
                    'text' => $displayname,
                ];
            }, $contests);
        } else {
            throw new NotFoundHttpException("Unknown AJAX data type: " . $datatype);
        }

        return $this->json(['results' => $results]);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route(path: '/refresh-cache', name: 'jury_refresh_cache')]
    public function refreshCacheAction(Request $request, ScoreboardService $scoreboardService): Response
    {
        // Note: we use a XMLHttpRequest here as Symfony does not support
        // streaming Twig output.

        $contests = $this->dj->getCurrentContests();
        if ($cid = $request->request->get('cid')) {
            if (!isset($contests[$cid])) {
                throw new BadRequestHttpException(sprintf('Contest %s not found', $cid));
            }
            $contests = [$cid => $contests[$cid]];
        } elseif ($request->cookies->has('domjudge_cid') &&
                  ($contest = $this->dj->getCurrentContest())) {
            $contests = [$contest->getExternalid() => $contest];
        }

        if ($request->isXmlHttpRequest() && $request->isMethod('POST')) {
            $progressReporter = function (int $progress, string $log, ?string $message = null): void {
                echo Utils::jsonEncode(['progress' => $progress, 'log' => htmlspecialchars($log), 'message' => $message]) . "\n";
                Utils::ob_flush_if_possible();
                flush();
            };
            return $this->streamResponse($this->requestStack, function () use ($contests, $progressReporter, $scoreboardService): void {
                $timeStart = microtime(true);

                $first = true;
                foreach ($contests as $contest) {
                    if (!$first) {
                        $progressReporter(0, '; ');
                    }
                    $first = false;
                    $scoreboardService->refreshCache($contest, $progressReporter);
                }

                $timeEnd = microtime(true);

                $progressReporter(100, '', sprintf(
                    'Scoreboard cache refresh completed in %.2lf seconds.',
                    $timeEnd - $timeStart
                ));
            });
        }

        return $this->render('jury/refresh_cache.html.twig', [
            'contests' => $contests,
            'contest' => count($contests) === 1 ? reset($contests) : null,
            'doRefresh' => $request->request->has('refresh'),
        ]);
    }

    #[IsGranted('ROLE_JURY')]
    #[Route(path: '/judging-verifier', name: 'jury_judging_verifier')]
    public function judgingVerifierAction(Request $request): Response
    {
        /** @var Submission[] $submissions */
        $submissions = [];
        /** @var ContestProblem[] $problems */
        $problems = [];
        $numChecked   = 0;
        $numUnchecked = 0;

        $unexpected = [];
        $multiple   = [];
        $verified   = [];
        $nomatch    = [];
        $earlier    = [];
        $hasExpectedScore = false;

        $verifier = 'auto-verifier';

        $verifyMultiple = (bool)$request->get('verify_multiple', false);

        $contest = $this->dj->getCurrentContest();
        if ($contest) {
            $problems = $contest->getProblems();
            $submissions = $this->em->createQueryBuilder()
                ->from(Submission::class, 's')
                ->join('s.judgings', 'j', Join::WITH, 'j.valid = 1')
                ->select('s', 'j')
                ->andWhere('s.contest = :contest')
                ->andWhere('j.result IS NOT NULL')
                ->setParameter('contest', $contest)
                ->getQuery()
                ->getResult();
        }

        foreach ($submissions as $submission) {
            // As we only load the needed judging, this will automatically be the first one
            /** @var Judging $judging */
            $judging         = $submission->getJudgings()->first();
            /** @var string[]|null $expectedResults */
            $expectedResults = $submission->getExpectedResults();
            $expectedScore   = $submission->getExpectedScore();
            $submissionId    = $submission->getExternalid();
            $submissionFiles = $submission->getFiles();

            $result = mb_strtoupper($judging->getResult());
            $actualScore = $judging->getScore();
            if ($expectedScore !== null || $submission->getProblem()->isScoringProblem()) {
                $hasExpectedScore = true;
            }
            $entry = [
                'files' => $submissionFiles,
                'actual' => $result,
                'expected' => $expectedResults,
                'actualScore' => $actualScore,
                'expectedScore' => $expectedScore,
                'contestProblem' => $submission->getContestProblem(),
                'contest' => $submission->getContest(),
            ];

            $hasExpectation = !empty($expectedResults) || $expectedScore !== null;

            if ($hasExpectation && !$judging->getVerified()) {
                $numChecked++;

                // Check expected results (for result-based verification)
                $resultMatches = true;
                if (!empty($expectedResults)) {
                    $resultMatches = in_array($result, $expectedResults);
                }

                // Check expected score (for score-based verification)
                $scoreMatches = true;
                if ($expectedScore !== null) {
                    // Use bccomp for precise decimal comparison
                    $scoreMatches = bccomp((string)$actualScore, (string)$expectedScore, 9) === 0;
                }

                if (!$resultMatches || !$scoreMatches) {
                    $unexpected[$submissionId] = $entry;
                } elseif (!empty($expectedResults) && count($expectedResults) > 1) {
                    if ($verifyMultiple) {
                        // Judging result is as expected, set judging to verified.
                        $judging
                            ->setVerified(true)
                            ->setJuryMember($verifier);
                        $entry['verified'] = true;
                    } else {
                        $entry['verified'] = false;
                    }
                    $multiple[$submissionId] = $entry;
                } else {
                    // Judging result/score is as expected, set judging to verified.
                    $judging
                        ->setVerified(true)
                        ->setJuryMember($verifier);
                    $entry['verified'] = true;
                    $verified[$submissionId] = $entry;
                }
            } else {
                $numUnchecked++;

                if (!$hasExpectation) {
                    $entry['verified'] = false;
                    $nomatch[$submissionId] = $entry;
                } else {
                    $entry['verified'] = true;
                    $earlier[$submissionId] = $entry;
                }
            }
        }

        $this->em->flush();

        return $this->render('jury/check_judgings.html.twig', [
            'numChecked' => $numChecked,
            'numUnchecked' => $numUnchecked,
            'unexpected' => $unexpected,
            'multiple' => $multiple,
            'verified' => $verified,
            'nomatch' => $nomatch,
            'earlier' => $earlier,
            'problems' => $problems,
            'contestId' => $this->dj->getCurrentContest()?->getExternalid(),
            'verifyMultiple' => $verifyMultiple,
            'hasExpectedScore' => $hasExpectedScore,
        ]);
    }

    #[Route(path: '/change-contest/{contestId}', name: 'jury_change_contest')]
    public function changeContestAction(Request $request, RouterInterface $router, string $contestId): Response
    {
        $referer = $request->headers->get('referer');
        if ($this->isLocalReferer($router, $request)) {
            if ($contestId === '-1' && str_contains($referer, '/jury/contests/')) {
                // When changing to "no contest", don't redirect to contest-scoped URLs
                // because the ContestCookieListener would override the cookie.
                $response = $this->redirectToRoute('jury_index');
            } else {
                // When switching between contests, rewrite the contest ID in the URL
                // so the ContestCookieListener doesn't override the new selection.
                // Use ${1}: with '$1', a contest ID starting with a digit would turn it into $12 etc.
                $newReferer = preg_replace('#(/jury/contests/)[^/?\#/]+#', '${1}' . $contestId, $referer);
                // A submission or clarification belongs to a single contest, so the same page in
                // the new contest would be a 404: go to the list of the new contest instead.
                $newReferer = preg_replace(
                    '#(/jury/contests/[^/?\#]+/(?:submissions|clarifications))/(?!send(?:[?\#]|$))[^?\#]*(?:[?\#].*)?$#',
                    '${1}', $newReferer);
                $response = new RedirectResponse($newReferer);
            }
        } else {
            $response = $this->redirectToRoute('jury_index');
        }
        return $this->dj->setCookie('domjudge_cid', $contestId, 0, null, '', false, false,
                                                 $response);
    }

    #[Route(path: "/adminer", name: "jury_adminer")]
    #[IsGranted("ROLE_ADMIN")]
    public function adminer(
        #[Autowire('%domjudge.etcdir%')] string $etcDir,
        #[Autowire('%domjudge.vendordir%')] string $vendorDir,
    ): Response {
        if (!$this->config->get('adminer_enabled')) {
            throw new NotFoundHttpException();
        }

        // The adminer_object method needs this variable to know where to find the credentials
        $GLOBALS['etcDir'] = $etcDir;

        $adminerVersion = ltrim(InstalledVersions::getPrettyVersion('vrana/adminer'), 'v');

        // Use output buffering since the streamed response doesn't work because Adminer needs the session
        ob_start();
        include_once "$vendorDir/vrana/adminer/adminer-$adminerVersion-mysql.php";
        $resp = ob_get_clean();

        return new Response($resp);
    }
}
