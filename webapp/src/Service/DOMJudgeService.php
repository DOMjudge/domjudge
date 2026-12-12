<?php declare(strict_types=1);

namespace App\Service;

use App\DataTransferObject\ContestStatus;
use App\Doctrine\DBAL\Types\JudgeTaskType;
use App\Entity\AssetEntityInterface;
use App\Entity\AuditLog;
use App\Entity\Contest;
use App\Entity\ContestProblem;
use App\Entity\Executable;
use App\Entity\ExecutableFile;
use App\Entity\ExternalSourceWarning;
use App\Entity\ImmutableExecutable;
use App\Entity\InternalError;
use App\Entity\Judgehost;
use App\Entity\JudgeTask;
use App\Entity\Judging;
use App\Entity\Language;
use App\Entity\Problem;
use App\Entity\ProblemAttachment;
use App\Entity\QueueTask;
use App\Entity\Rejudging;
use App\Entity\ScoreCache;
use App\Entity\Submission;
use App\Entity\SubmissionSource;
use App\Entity\Team;
use App\Entity\TeamAffiliation;
use App\Entity\TeamCategory;
use App\Entity\Testcase;
use App\Utils\FreezeData;
use App\Utils\UpdateStrategy;
use App\Utils\Utils;
use DateTime;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Exception;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment;
use ZipArchive;

#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
class DOMJudgeService implements ResetInterface
{
    protected ?Executable $defaultCompareExecutable = null;
    protected ?Executable $defaultRunExecutable = null;

    private string $localVersionString = '';

    /** @var array<string, string[]> */
    private array $assetFilesCache = [];

    /** @var \WeakMap<Request, array<string, Contest[]>>|null */
    private ?\WeakMap $currentContestsCache = null;

    public function reset(): void
    {
        $this->assetFilesCache = [];
        $this->currentContestsCache = null;
        $this->defaultCompareExecutable = null;
        $this->defaultRunExecutable = null;
    }

    public function postFlush(): void
    {
        $this->currentContestsCache = null;
    }

    public function onClear(): void
    {
        $this->currentContestsCache = null;
    }

    final public const EVAL_DEFAULT = 0;
    final public const EVAL_LAZY = 1;
    final public const EVAL_FULL = 2;
    final public const EVAL_DEMAND = 3;
    final public const EVAL_ANALYST = 4;

    // Regex external identifiers must adhere to. Note that we are not checking whether it
    // does not start with a dot or dash or ends with a dot. We could but it would make the
    // regex way more complicated and would also complicate the logic in ImportExportService::importContestYaml.
    final public const EXTERNAL_IDENTIFIER_REGEX = '/^[a-zA-Z0-9_.-]+$/';

    // Temporary base path used while rendering the static scoreboard ZIP, so all used assets can be detected.
    final public const SCOREBOARD_ZIP_BASE_PATH = '/CHANGE_ME';

    final public const MIMETYPE_TO_EXTENSION = [
        'image/png'     => 'png',
        'image/jpeg'    => 'jpg',
        'image/svg+xml' => 'svg',
    ];

    final public const EXTENSION_TO_MIMETYPE = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'svg' => 'image/svg+xml',
    ];

    public function __construct(
        protected readonly AuthorizedUserService $authService,
        protected readonly ClarificationService $clarificationService,
        protected readonly EntityManagerInterface $em,
        protected readonly BalloonService $balloonService,
        protected readonly LoggerInterface $logger,
        protected readonly RequestStack $requestStack,
        protected readonly ParameterBagInterface $params,
        protected readonly TokenStorageInterface $tokenStorage,
        protected readonly HttpKernelInterface $httpKernel,
        protected readonly ConfigurationService $config,
        protected readonly RouterInterface $router,
        protected readonly Environment $twig,
        #[Autowire('%kernel.project_dir%')]
        protected string $projectDir,
        #[Autowire('%domjudge.vendordir%')]
        protected string $vendorDir,
        #[Autowire('%domjudge.nodemodulesdir%')]
        protected string $nodeModulesDir,
        #[Autowire('%domjudge.version%')]
        protected readonly string $domjudgeVersion,
        #[Autowire('%domjudge.installmethod%')]
        protected readonly string $domjudgeInstallMethod,
    ) {}

    /**
     * Return all the contests that are currently active indexed by contest ID.
     *
     * @param int|null $onlyOfTeam  Get only contests for the given team.
     * @param bool     $alsofuture  If true, also get future contests.
     * @param bool     $onlyPublic  If true, only get the contests visible on the public interface: the public ones, plus
     *                              the ones the logged-in user has access to (all for jury, its own for a team).
     *                              Only allowed when $onlyOfTeam is not specified.
     * @param bool     $honorCookie If true, return the currently selected contest if selected by the contest cookie
     *
     * @return Contest[]
     */
    public function getCurrentContests(
        ?int $onlyOfTeam = null,
        bool $alsofuture = false,
        bool $onlyPublic = false,
        bool $honorCookie = false
    ): array {
        if ($onlyPublic && isset($onlyOfTeam)) {
            throw new InvalidArgumentException('Not allowed to specify a team and requesting public only.');
        }
        $request = $this->requestStack->getCurrentRequest();
        $user = $onlyPublic ? $this->authService->getUser() : null;
        $jury = $onlyPublic && $this->authService->checkRole('jury');
        $team = $onlyPublic && $this->authService->checkRole('team');
        $teamId = $team ? $user?->getTeam()?->getTeamid() : null;
        $key = serialize([
            $onlyOfTeam, $alsofuture, $onlyPublic, $honorCookie,
            $user?->getUserid(), $jury, $team, $teamId,
            $honorCookie ? $this->getCurrentContestCookie() : null,
        ]);
        if ($request !== null) {
            $this->currentContestsCache ??= new \WeakMap();
            $memo = $this->currentContestsCache[$request] ?? [];
            if (isset($memo[$key])) {
                return $memo[$key];
            }
        }
        if ($honorCookie) {
            $contest = $this->getCurrentContest(onlyOfTeam: $onlyOfTeam, onlyPublic: $onlyPublic);
            if ($contest) {
                return $this->cacheCurrentContests($request, $key, [$contest->getExternalid() => $contest]);
            }
        }

        $now = Utils::now();
        $qb  = $this->em->createQueryBuilder();
        $qb->select('c')->from(Contest::class, 'c', 'c.externalid');
        if (isset($onlyOfTeam)) {
            $this->filterContestsAccessibleByTeam($qb, $onlyOfTeam);
        } elseif ($onlyPublic && !$jury) {
            // Only users acting as a team get access to their team's contests, not e.g. a balloon runner linked to one.
            if ($teamId === null) {
                $qb->andWhere('c.public = 1');
            } else {
                $this->filterContestsAccessibleByTeam($qb, $teamId, orPublic: true);
            }
        }
        $qb->andWhere('c.enabled = 1')
            ->andWhere('c.deactivatetime IS NULL OR c.deactivatetime > :now')
            ->setParameter('now', $now)
            ->orderBy('c.activatetime');

        if (!$alsofuture) {
            $qb->andWhere('c.activatetime <= :now');
        }

        return $this->cacheCurrentContests($request, $key, $qb->getQuery()->getResult());
    }

    /**
     * @param Contest[] $contests
     * @return Contest[]
     */
    private function cacheCurrentContests(?Request $request, string $key, array $contests): array
    {
        if ($request !== null) {
            $this->currentContestsCache ??= new \WeakMap();
            $memo = $this->currentContestsCache[$request] ?? [];
            $memo[$key] = $contests;
            $this->currentContestsCache[$request] = $memo;
        }
        return $contests;
    }

    /**
     * Limit the contests in the query (aliased 'c') to the ones the given team has access to.
     */
    private function filterContestsAccessibleByTeam(QueryBuilder $qb, int $teamId, bool $orPublic = false): void
    {
        // Use subqueries instead of joining the teams: joining multiplies the rows per contest
        // by the number of teams in it, which all need to be hydrated.
        $viaTeam = $this->em->createQueryBuilder()
            ->select('ct_c.cid')
            ->from(Contest::class, 'ct_c')
            ->innerJoin('ct_c.teams', 'ct_t')
            ->andWhere('ct_t.teamid = :teamid')
            ->getDQL();
        $viaCategory = $this->em->createQueryBuilder()
            ->select('tc_c.cid')
            ->from(Contest::class, 'tc_c')
            ->innerJoin('tc_c.team_categories', 'tc_tc')
            ->innerJoin('tc_tc.teams', 'tc_t')
            ->andWhere('tc_t.teamid = :teamid')
            ->getDQL();
        $condition = sprintf('c.cid IN (%s) OR c.cid IN (%s) OR c.openToAllTeams = 1', $viaTeam, $viaCategory);
        if ($orPublic) {
            $condition = 'c.public = 1 OR ' . $condition;
        }
        $qb->andWhere($condition)
            ->setParameter('teamid', $teamId);
    }

    public function getCurrentContestCookie(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return null;
        }

        // Prefer contestId from route over cookie, so the UI matches the current page.
        $contestId = $request->attributes->get('contestId');
        if ($contestId !== null) {
            return $contestId;
        }

        return $request->cookies->get('domjudge_cid');
    }

    /**
     * Get the currently selected contest.
     * @param int|null $onlyOfTeam Get only contests for the given team.
     * @param bool     $onlyPublic If true, only get public contests. Only allowed when $onlyOfTeam is not specified.
     */
    public function getCurrentContest(?int $onlyOfTeam = null, bool $onlyPublic = false): ?Contest
    {
        $contests = $this->getCurrentContests($onlyOfTeam, onlyPublic: $onlyPublic);
        if ($this->requestStack->getCurrentRequest()) {
            $selected_cid = $this->getCurrentContestCookie();
            if ($selected_cid == -1) {
                return null;
            }

            foreach ($contests as $contest) {
                if ($contest->getExternalid() == $selected_cid) {
                    return $contest;
                }
            }
        }
        if (count($contests) > 0) {
            return reset($contests);
        }
        return null;
    }

    public function getContest(int $cid): ?Contest
    {
        return $this->em->getRepository(Contest::class)->find($cid);
    }

    /**
     * Get a contest by its external ID, throwing NotFoundHttpException if not found.
     */
    public function getContestByExternalId(string $externalId): Contest
    {
        $contest = $this->em->getRepository(Contest::class)->findByExternalId($externalId);
        if (!$contest) {
            throw new NotFoundHttpException(sprintf('Contest with ID \'%s\' not found', $externalId));
        }
        return $contest;
    }

    public function getTeam(?int $teamid): ?Team
    {
        return $this->em->getRepository(Team::class)->find($teamid);
    }

    public function getProblem(?int $probid): ?Problem
    {
        return $this->em->getRepository(Problem::class)->find($probid);
    }

    public function getClientIp(): string
    {
        return $this->requestStack->getMainRequest()->getClientIp();
    }

    /**
     * @return bool|float|int|string|InputBag<string|int|float|bool|null>|null
     */
    public function getCookie(string $cookieName): bool|float|int|string|InputBag|null
    {
        if (!$this->requestStack->getCurrentRequest()) {
            return null;
        }
        return $this->requestStack->getCurrentRequest()->cookies->get($cookieName);
    }

    public function setCookie(
        string $cookieName,
        string $value = '',
        int $expire = 0,
        ?string $path = null,
        string $domain = '',
        bool $secure = false,
        bool $httponly = false,
        ?Response $response = null
    ): Response {
        if ($response === null) {
            $response = new Response();
        }
        if ($path === null) {
            $path = $this->requestStack->getCurrentRequest()->getBasePath() ?: '/';
        }

        $response->headers->setCookie(Cookie::create($cookieName, $value, $expire, $path, $domain, $secure, $httponly, false, null));

        return $response;
    }

    public function clearCookie(
        string $cookieName,
        ?string $path = null,
        string $domain = '',
        bool $secure = false,
        bool $httponly = false,
        ?Response $response = null
    ): Response {
        if ($response === null) {
            $response = new Response();
        }
        if ($path === null) {
            $path = $this->requestStack->getCurrentRequest()->getBasePath() ?: '/';
        }

        $response->headers->clearCookie($cookieName, $path, $domain, $secure, $httponly);
        return $response;
    }

    /**
     * @return list<array{clarid: string, body: string}>
     */
    public function getUnreadClarifications(): array
    {
        $user           = $this->authService->getUser();
        $team           = $user->getTeam();
        $clarifications = $team->getUnreadClarifications();
        $contest        = $this->getCurrentContest($team->getTeamId());
        $unreadClarifications = [];
        if ($contest === null) {
            return $unreadClarifications;
        }
        foreach ($clarifications as $clar) {
            if ($clar->getContest()->getCid() === $contest->getCid()) {
                $unreadClarifications[] = [
                    'clarid' => $clar->getExternalid(),
                    'body' => $clar->getBody(),
                ];
            }
        }
        return $unreadClarifications;
    }

    /**
     * @return list<array{submitid: int, externalid: string, judgingid: int, cid: int, result: string, probname: string, submittime: float, score: string|null}>
     */
    public function getJudgingNotifications(): array
    {
        $user    = $this->authService->getUser();
        $team    = $user->getTeam();
        if ($team === null) {
            return [];
        }
        $contest = $this->getCurrentContest($team->getTeamId());
        if ($contest === null) {
            return [];
        }

        $queryBuilder = $this->em->createQueryBuilder()
            ->select('s.submitid', 's.externalid', 'j.judgingid', 'IDENTITY(s.contest) AS cid', 'j.result', 'j.score', 'p.name AS probname', 's.submittime')
            ->from(Judging::class, 'j')
            ->join('j.submission', 's')
            ->join('s.contest_problem', 'cp')
            ->join('cp.problem', 'p')
            ->andWhere('j.valid = true')
            ->andWhere('j.result IS NOT NULL')
            ->andWhere('j.endtime > :since')
            ->andWhere('s.team = :team')
            ->andWhere('s.contest = :contest')
            ->setParameter('since', time() - 10 * 60)
            ->setParameter('team', $team)
            ->setParameter('contest', $contest);

        if ($this->config->get('verification_required')) {
            $queryBuilder->andWhere('j.verified = 1');
        }

        // Like the submission list, do not reveal results of submissions after the contest end.
        if (!$this->config->get('show_too_late_result')) {
            $queryBuilder
                ->andWhere('s.submittime < :endtime')
                ->setParameter('endtime', $contest->getEndtime());
        }

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * @return array{clarifications: array<array{clarid: int, body: string}>,
     *               judgehosts: array<array{hostname: string, polltime: float}>,
     *               rejudgings: array<array{rejudgingid: int, starttime: string, endtime: string|float}>,
     *               internal_errors: array<array{errorid: int, description: string}>,
     *               balloons: array<array{balloonid: int, name: string, location: string|null, pname: string}>,
     *               shadow_difference_count: int,
     *               external_contest_source_is_down: bool,
     *               external_source_warning_count: int}
     */
    public function getUpdates(): array
    {
        $contest = $this->getCurrentContest();

        $clarifications                = [];
        $judgehosts                    = [];
        $rejudgings                    = [];
        $internal_errors               = [];
        $balloons                      = [];
        $shadow_difference_count       = 0;
        $down_external_contest_source  = null;
        $external_source_warning_count = [];

        if ($this->authService->checkRole('jury')) {
            if ($contest) {
                $clarifications = $this->clarificationService->getQueryBuilder(externalContestId: $contest->getExternalid(), includeProblemsOutsideContest: true)
                    ->select('clar.externalid', 'clar.body')
                    ->andWhere('clar.sender IS NOT NULL')
                    ->andWhere('clar.answered = false')
                    ->getQuery()->getResult();
            }

            $judgehosts = $this->em->createQueryBuilder()
                ->select('j.judgehostid', 'j.hostname', 'j.polltime')
                ->from(Judgehost::class, 'j')
                ->andWhere('j.enabled = 1')
                ->andWhere('j.hidden = 0')
                ->andWhere('j.polltime < :i')
                ->setParameter('i', time() - $this->config->get('judgehost_critical'))
                ->getQuery()->getResult();

            $rejudgings = $this->em->createQueryBuilder()
                ->select('r.rejudgingid, r.starttime, r.endtime')
                ->from(Rejudging::class, 'r')
                ->andWhere('r.endtime is null');
            if ($contest !== null) {
                $rejudgings = $rejudgings->join('r.submissions', 's')
                    ->andWhere('s.contest = :contest')
                    ->setParameter('contest', $contest->getCid())
                    ->distinct();
            }
            $rejudgings = $rejudgings->getQuery()->getResult();
        }

        if ($this->authService->checkRole('admin')) {
            $internal_errors = $this->em->createQueryBuilder()
                ->select('ie.errorid', 'ie.description')
                ->from(InternalError::class, 'ie')
                ->andWhere('ie.status = :status')
                ->setParameter('status', 'open')
                ->getQuery()->getResult();

            if ($this->shadowMode()) {
                if ($contest) {
                    if ($contest->getShadowCompareByScore()) {
                        // Score-based comparison: for scoring problems, only score matters
                        $hasDifference = 's.importError IS NOT NULL'
                            . ' OR (j.result IS NOT NULL AND BIT_AND(p.types, :scoringType) = 0 AND ej.result != j.result)'
                            . ' OR (j.result IS NOT NULL AND BIT_AND(p.types, :scoringType) > 0 AND ABS(j.score - ej.score) > :scoreDiffEpsilon)';
                    } else {
                        // Verdict-based comparison (current behavior)
                        $hasDifference = '(j.result IS NOT NULL AND ej.result != j.result)'
                            . ' OR s.importError IS NOT NULL'
                            . ' OR (j.result IS NOT NULL AND ABS(j.score - ej.score) > :scoreDiffEpsilon'
                            . '     AND BIT_AND(p.types, :scoringType) > 0)';
                    }
                    $shadow_difference_count = $this->em->createQueryBuilder()
                        ->from(Submission::class, 's')
                        ->innerJoin('s.external_judgements', 'ej', Join::WITH, 'ej.valid = 1')
                        ->leftJoin('s.judgings', 'j', Join::WITH, 'j.valid = 1')
                        ->innerJoin('s.problem', 'p')
                        ->select('COUNT(s.submitid)')
                        ->andWhere('s.contest = :contest')
                        ->andWhere('s.source = :external')
                        ->setParameter('external', SubmissionSource::SHADOWING)
                        ->andWhere('ej.result IS NOT NULL')
                        ->andWhere($hasDifference)
                        ->andWhere('ej.verified = false')
                        ->setParameter('contest', $contest)
                        ->setParameter('scoringType', Problem::TYPE_SCORING)
                        ->setParameter('scoreDiffEpsilon', $contest->getScoreDiffEpsilon())
                        ->getQuery()
                        ->getSingleScalarResult();
                }

                $down_external_contest_source = $this->em->createQueryBuilder()
                    ->select('c.cid', 'c.externalSourceLastPollTime')
                    ->from(Contest::class, 'c')
                    ->andWhere('c = :contest')
                    ->andWhere('c.externalSourceEnabled = true')
                    ->andWhere('c.externalSourceLastPollTime < :i OR c.externalSourceLastPollTime is NULL OR c.externalSourceLastHttpCode != 200')
                    ->setParameter('contest', $contest)
                    ->setParameter('i', time() - $this->config->get('external_contest_source_critical'))
                    ->getQuery()->getOneOrNullResult();

                $external_source_warning_count = $this->em->createQueryBuilder()
                    ->select('COUNT(w.extwarningid)')
                    ->from(ExternalSourceWarning::class, 'w')
                    ->andWhere('w.contest = :contest')
                    ->setParameter('contest', $contest)
                    ->getQuery()
                    ->getSingleScalarResult();
            }
        }

        if ($this->authService->checkRole('balloon') && $contest) {
            $balloons = array_map(function ($balloon) {
                return [
                    'balloonid' => $balloon['data']['balloonid'],
                    'name' => $balloon['data']['team']->getName(),
                    'location' => $balloon['data']['location'],
                    'pname' => $balloon['data']['contestproblem']->getProblem()->getName(),
                ];
            }, $this->balloonService->collectBalloonTable($contest, true));
        }

        return [
            'clarifications' => $clarifications,
            'judgehosts' => $judgehosts,
            'rejudgings' => $rejudgings,
            'internal_errors' => $internal_errors,
            'balloons' => $balloons,
            'shadow_difference_count' => $shadow_difference_count,
            'external_contest_source_is_down' => $down_external_contest_source !== null,
            'external_source_warning_count' => $external_source_warning_count,
        ];
    }

    /**
     * Run the given callable with all roles enabled.
     *
     * This will result in all calls to checkRole() to return true.
     */
    public function withAllRoles(callable $callable, ?UserInterface $user = null): void
    {
        $currentToken = $this->tokenStorage->getToken();
        // We need a 'user' to create a token. However, even if you
        // are not logged in, a (anonymous) user is returned. This
        // check is just here to make sure the code does not crash
        // in strange circumstances.
        if (!$user && $currentToken && $currentToken->getUser()) {
            $user = $currentToken->getUser();
        }
        if ($user) {
            $this->tokenStorage->setToken(
                new UsernamePasswordToken(
                    $user,
                    'main',
                    ['ROLE_ADMIN']
                )
            );
        }
        $callable();
        $this->tokenStorage->setToken($currentToken);
    }

    /**
     * Log an action to the auditlog table.
     */
    public function auditlog(
        string $datatype,
        string|null $dataid,
        string $action,
        mixed $extraInfo = null,
        ?string $forceUsername = null,
        string|null $cid = null
    ): void {
        if (!empty($forceUsername)) {
            $user = $forceUsername;
        } else {
            $user = $this->authService->getUser() ? $this->authService->getUser()->getUsername() : null;
        }

        $auditLog = new AuditLog();
        $auditLog
            ->setLogtime(Utils::now())
            ->setCid($cid)
            ->setUser($user)
            ->setDatatype($datatype)
            ->setDataid((string)$dataid)
            ->setAction($action)
            ->setExtrainfo($extraInfo);

        $this->em->persist($auditLog);
        $this->em->flush();
    }

    /**
     * Call alert plugin program to perform user configurable action on
     * important system events. See default alert script for more details.
     */
    public function alert(string $messageType, string $description = ''): void
    {
        $alert = $this->params->get('domjudge.libdir') . '/alert';
        system(sprintf('%s %s %s &', $alert, escapeshellarg($messageType), escapeshellarg($description)));
    }

    /**
     * Dis- or re-enable what caused an internal error.
     *
     * @param array{kind: string, probid?: string, hostname?: string, langid?: string,
     *              execid?: string, testcaseid?: string} $disabled
     */
    public function setInternalError(array $disabled, ?Contest $contest, ?bool $enabled): void
    {
        switch ($disabled['kind']) {
            case 'problem':
                $this->em->createQueryBuilder()
                    ->update(ContestProblem::class, 'p')
                    ->set('p.allowJudge', ':enabled')
                    ->andWhere('p.contest = :cid')
                    ->andWhere('p.problem = :probid')
                    ->setParameter('enabled', $enabled)
                    ->setParameter('cid', $contest)
                    ->setParameter('probid', $disabled['probid'])
                    ->getQuery()
                    ->execute();
                break;
            case 'judgehost':
                $this->em->createQueryBuilder()
                    ->update(Judgehost::class, 'j')
                    ->set('j.enabled', ':enabled')
                    ->andWhere('j.hostname = :hostname')
                    ->setParameter('enabled', $enabled)
                    ->setParameter('hostname', $disabled['hostname'])
                    ->getQuery()
                    ->execute();
                break;
            case 'language':
                $this->em->createQueryBuilder()
                    ->update(Language::class, 'lang')
                    ->set('lang.allowJudge', ':enabled')
                    ->andWhere('lang.langid = :langid')
                    ->setParameter('enabled', $enabled)
                    ->setParameter('langid', $disabled['langid'])
                    ->getQuery()
                    ->execute();
                break;
            case 'executable':
                /** @var Executable $executable */
                $executable = $this->em->getRepository(Executable::class)
                    ->findOneBy(['execid' => $disabled['execid']]);
                foreach ($executable->getLanguages() as $language) {
                    /** @var Language $language */
                    $language->setAllowJudge($enabled);
                }
                foreach ($this->getProblemsForExecutable($executable) as $problem) {
                    /** @var ContestProblem $contestProblem */
                    foreach ($problem->getContestProblems() as $contestProblem) {
                        $contestProblem->setAllowJudge($enabled);
                    }
                }
                // FIXME: Also disable debug scripts
                $this->em->flush();
                if ($enabled) {
                    foreach ($executable->getLanguages() as $language) {
                        /** @var Language $language */
                        if ($language->getAllowJudge()) {
                            $this->unblockJudgeTasksForLanguage($language->getLangid());
                        }
                    }
                    foreach ($this->getProblemsForExecutable($executable) as $problem) {
                        $this->unblockJudgeTasksForProblem($problem->getProbid());
                    }
                }
                break;
            case 'testcase':
                /** @var Testcase $testcase */
                $testcase = $this->em->getRepository(Testcase::class)
                    ->findOneBy(['testcaseid' => $disabled['testcaseid']]);
                /** @var Problem $problem */
                $problem = $testcase->getProblem();
                foreach ($problem->getContestProblems() as $contestProblem) {
                    /** @var ContestProblem $contestProblem */
                    $contestProblem->setAllowJudge($enabled);
                }
                $this->em->flush();
                if ($enabled) {
                    $this->unblockJudgeTasksForProblem($problem->getProbid());
                }
                break;
            default:
                throw new HttpException(500, sprintf("unknown internal error kind '%s'", $disabled['kind']));
        }
    }

    /**
     * Perform an internal API request to the given URL with the given data.
     *
     * @param array<string, string[]> $queryOrPostData
     * @param UploadedFile[] $files
     *
     * @return mixed|null
     */
    public function internalApiRequest(string $url, string $method = Request::METHOD_GET, array $queryOrPostData = [], array $files = [], bool $throw = false)
    {
        $request  = Request::create('/api' . $url, $method, $queryOrPostData, [], $files);
        if ($this->requestStack->getCurrentRequest() && $this->requestStack->getCurrentRequest()->hasSession()) {
            $request->setSession($this->requestStack->getSession());
        } else {
            $request->setSession(new Session());
        }
        $response = $this->httpKernel->handle($request, HttpKernelInterface::SUB_REQUEST);

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            if ($throw) {
                throw new HttpException($status, $response->getContent());
            }
            $this->logger->warning(
                "executing internal %s request to url %s: http status code: %d, response: %s",
                [ $method, $url, $status, $response ]
            );
            return null;
        }

        if ($response instanceof StreamedResponse) {
            ob_start(flags: PHP_OUTPUT_HANDLER_REMOVABLE);
            $response->sendContent();
            $content = ob_get_clean();
        } else {
            $content = $response->getContent();
        }

        return $content;
    }

    public function getDomjudgeEtcDir(): string
    {
        return $this->params->get('domjudge.etcdir');
    }

    public function getDomjudgeTmpDir(): string
    {
        return $this->params->get('domjudge.tmpdir');
    }

    public function getDomjudgeWebappDir(): string
    {
        return $this->params->get('domjudge.webappdir');
    }

    /**
     * @return array{'name': string, 'link'?: string, 'icon'?: string}
     */
    public function getDocLinks(): array
    {
        return $this->params->get('domjudge.doc_links');
    }

    public function getCacheDir(): string
    {
        return $this->params->get('kernel.cache_dir');
    }

    public function openZipFile(string $filename): ZipArchive
    {
        $zip = new ZipArchive();
        $res = $zip->open($filename, ZipArchive::CHECKCONS);
        if ($res === ZipArchive::ER_NOZIP) {
            throw new BadRequestHttpException('No valid ZIP archive given.');
        } elseif ($res === ZipArchive::ER_INCONS) {
            throw new BadRequestHttpException(
                'ZIP archive is inconsistent; this can happen when using built-in graphical ZIP tools on Mac OS or Ubuntu,'
            . ' use the command line zip tool instead, e.g.: zip -r ../problemarchive.zip *');
        } elseif ($res === ZIPARCHIVE::ER_MEMORY) {
            throw new ServiceUnavailableHttpException(null, 'Not enough memory to extract ZIP archive.');
        } elseif ($res !== true) {
            $fileSize = file_exists($filename) ? filesize($filename) : 'file not found';
            throw new ServiceUnavailableHttpException(null,
                sprintf('Unknown error while extracting ZIP archive (error code: %s, file size: %s, path: %s).',
                    print_r($res, true),
                    is_int($fileSize) ? sprintf('%d bytes', $fileSize) : $fileSize,
                    $filename
                ));
        }

        return $zip;
    }

    /**
     * Print the given file using the print command.
     *
     * Returns array with two elements: first a boolean indicating
     * overall success, and second the data returned from the print command.
     *
     * @param string      $filename The on-disk file to be printed out
     * @param string      $origname The original filename as submitted by the team
     * @param string|null $language Langid of the programming language this file is in
     * @param bool        $asTeam   Print the file as the team associated with the user
     * @return array{0: bool, 1: string}
     */
    public function printUserFile(
        string $filename,
        string $origname,
        ?string $language,
        ?bool $asTeam = false,
    ): array {
        $user = $this->authService->getUser();
        $team = $user->getTeam();
        if ($asTeam && $team !== null) {
            $teamid = $team->getLabel() ?? $team->getExternalid();
            return $this->printFile($filename, $origname, $language, $user->getUserIdentifier(), $team->getEffectiveName(), $teamid, $team->getLocation());
        }
        return $this->printFile($filename, $origname, $language, $user->getUserIdentifier());
    }

    /**
     * Print the given file using the print command.
     *
     * Returns array with two elements: first a boolean indicating
     * overall success, and second the data returned from the print command.
     *
     * @param string      $filename The on-disk file to be printed out
     * @param string      $origname The original filename as submitted by the team
     * @param string|null $language External ID of the programming language this file is in
     * @param string      $username Username of the print job submitter
     * @param string|null $teamname Teamname of the team this user belongs to, if any
     * @param string|null $teamid   Teamid of the team this user belongs to, if any
     * @param string|null $location Location of the team, if any.
     * @return array{0: bool, 1: string}
     */
    public function printFile(
        string $filename,
        string $origname,
        ?string $language,
        string $username,
        ?string $teamname = null,
        ?string $teamid = null,
        ?string $location = null
    ): array {
        $printCommand = $this->config->get('print_command');
        if (empty($printCommand)) {
            return [false, 'Printing not enabled'];
        }

        $replaces = [
            '[file]' => escapeshellarg($filename),
            '[original]' => escapeshellarg($origname),
            '[language]' => escapeshellarg($language ?? ''),
            '[username]' => escapeshellarg($username),
            '[teamname]' => escapeshellarg($teamname ?? ''),
            '[teamid]' => escapeshellarg($teamid ?? ''),
            '[location]' => escapeshellarg($location ?? ''),
        ];

        $cmd = str_replace(
            array_keys($replaces),
            array_values($replaces),
            $printCommand
        );

        exec($cmd, $output, $retval);

        return [$retval == 0, implode("\n", $output)];
    }

    /**
     * Get a ZIP with sample data.
     *
     * @return string Content of samples zip file.
     */
    public function getSamplesZipContent(ContestProblem $contestProblem): string
    {
        if ($contestProblem->getProblem()->isInteractiveProblem()) {
            throw new NotFoundHttpException(sprintf('Problem p%d has no downloadable samples', $contestProblem->getProbid()));
        }

        $zip = new ZipArchive();
        if (!($tempFilename = tempnam($this->getDomjudgeTmpDir(), "export-"))) {
            throw new ServiceUnavailableHttpException(null, 'Could not create temporary file.');
        }

        $res = $zip->open($tempFilename, ZipArchive::OVERWRITE);
        if ($res !== true) {
            throw new ServiceUnavailableHttpException(null, 'Could not create temporary zip file.');
        }

        $this->addSamplesToZip($zip, $contestProblem);

        if ($zip->numFiles === 0) {
            // Closing an archive without entries removes the file instead of writing it.
            $zip->close();
            throw new NotFoundHttpException(sprintf('Problem p%d has no downloadable samples', $contestProblem->getProbid()));
        }

        $zip->close();
        $zipFileContents = file_get_contents($tempFilename);
        unlink($tempFilename);
        return $zipFileContents;
    }

    protected function addSamplesToZip(ZipArchive $zip, ContestProblem $problem, ?string $directory = null): void
    {
        /** @var Testcase[] $testcases */
        $testcases = $this->em->createQueryBuilder()
            ->from(Testcase::class, 'tc')
            ->join('tc.content', 'tcc')
            ->select('tc', 'tcc')
            ->andWhere('tc.problem = :problem')
            ->andWhere('tc.sample = 1')
            ->setParameter('problem', $problem->getProblem())
            ->orderBy('tc.testcaseid')
            ->getQuery()
            ->getResult();

        foreach ($testcases as $index => $testcase) {
            foreach (['input', 'output'] as $type) {
                $extension = Testcase::EXTENSION_MAPPING[$type];

                $filename = sprintf("%s.%s", $index + 1, $extension);
                if ($directory) {
                    $filename = sprintf('%s/%s', $directory, $filename);
                }
                $content  = null;

                switch ($type) {
                    case 'input':
                        $content = $testcase->getContent()->getInput();
                        break;
                    case 'output':
                        $content = $testcase->getContent()->getOutput();
                        break;
                }

                $zip->addFromString($filename, $content);
            }
        }
    }

    public function getSamplesZipStreamedResponse(ContestProblem $contestProblem): StreamedResponse
    {
        $zipFileContent = $this->getSamplesZipContent($contestProblem);
        $outputFilename = sprintf('samples-%s.zip', $contestProblem->getShortname());
        return Utils::streamAsBinaryFile($zipFileContent, $outputFilename, 'zip');
    }

    public function checkIfSamplesZipForContest(Contest $contest): bool
    {
        // Note, we reload the contest with the problems and attachments, to reduce the number of queries
        // We do not load the testcases here since addSamplesToZip loads them
        $contestQuery = $this->em->createQueryBuilder()
            ->from(Contest::class, 'c')
            ->innerJoin('c.problems', 'cp')
            ->innerJoin('cp.problem', 'p')
            ->select('c', 'cp', 'p')
            ->andWhere('c.cid = :cid')
            ->andWhere('cp.allowSubmit = 1')
            ->setParameter('cid', $contest->getCid());

        /** @var ?Contest $contest */
        $contest = $contestQuery->getQuery()->getOneOrNullResult();
        // The inner joins yield no result when the contest has no submittable problems.
        if ($contest === null) {
            return false;
        }
        if ($contest->getContestProblemsetType()) {
            return true;
        }

        /** @var Problem[] $nonInteractiveProblems */
        $nonInteractiveProblems = (clone $contestQuery)
            ->innerJoin('p.testcases', 'tc')
            ->andWhere('tc.sample = 1')
            ->andWhere('BIT_AND(p.types, :interactiveType) = 0')
            ->setParameter('interactiveType', Problem::TYPE_INTERACTIVE)
            ->getQuery()
            ->getResult();
        if (!empty($nonInteractiveProblems)) {
            return true;
        }

        /** @var Problem[] $problemsWithProblemStatement */
        $problemsWithProblemStatement = (clone $contestQuery)
            ->join('p.problemStatementContent', 'content')
            ->getQuery()
            ->getResult();
        if (!empty($problemsWithProblemStatement)) {
            return true;
        }

        /** @var Problem[] $problemsWithAttachments */
        $problemsWithAttachments = (clone $contestQuery)
            ->innerJoin('p.attachments', 'a')
            ->getQuery()
            ->getResult();
        if (!empty($problemsWithAttachments)) {
            return true;
        }

        return false;
    }

    public function getSamplesZipForContest(Contest $contest): StreamedResponse
    {
        // When updating this, also update checkIfSamplesZipForContest.

        // Note, we reload the contest with the problems and attachments, to reduce the number of queries
        // We do not load the testcases here since addSamplesToZip loads them
        /** @var Contest $contest */
        $contest = $this->em->createQueryBuilder()
            ->from(Contest::class, 'c')
            ->innerJoin('c.problems', 'cp')
            ->innerJoin('cp.problem', 'p')
            ->leftJoin('p.attachments', 'a')
            ->leftJoin('p.problemStatementContent', 'content')
            ->select('c', 'cp', 'p', 'a', 'content')
            ->andWhere('c.cid = :cid')
            ->andWhere('cp.allowSubmit = 1')
            ->setParameter('cid', $contest->getCid())
            ->getQuery()
            ->getSingleResult();

        $zip = new ZipArchive();
        if (!($tempFilename = tempnam($this->getDomjudgeTmpDir(), "export-"))) {
            throw new ServiceUnavailableHttpException(null, 'Could not create temporary file.');
        }

        $res = $zip->open($tempFilename, ZipArchive::OVERWRITE);
        if ($res !== true) {
            throw new ServiceUnavailableHttpException(null, 'Could not create temporary zip file.');
        }

        /** @var ContestProblem $problem */
        foreach ($contest->getProblems() as $problem) {
            // We don't include the samples for interactive problems.
            if (!$problem->getProblem()->isInteractiveProblem()) {
                $this->addSamplesToZip($zip, $problem, $problem->getShortname());
            }

            if ($problem->getProblem()->getProblemstatementType()) {
                $filename    = sprintf('%s/statement.%s', $problem->getShortname(), $problem->getProblem()->getProblemstatementType());
                $zip->addFromString($filename, $problem->getProblem()->getProblemstatement());
            }

            /** @var ProblemAttachment $attachment */
            foreach ($problem->getProblem()->getAttachments() as $attachment) {
                $filename = sprintf('%s/attachments/%s', $problem->getShortname(), $attachment->getName());
                $zip->addFromString($filename, $attachment->getContent()->getContent());
                if ($attachment->getContent()->isExecutable()) {
                    // 100755 = regular file, executable
                    $zip->setExternalAttributesName(
                        $filename,
                        ZipArchive::OPSYS_UNIX,
                        octdec('100755') << 16
                    );
                }
            }
        }

        if ($contest->getContestProblemsetType()) {
            $filename = sprintf('contest.%s', $contest->getContestProblemsetType());
            $zip->addFromString($filename, $contest->getContestProblemset());
        }

        $zip->close();
        $zipFileContents = file_get_contents($tempFilename);
        unlink($tempFilename);

        return Utils::streamAsBinaryFile($zipFileContents, 'samples.zip', 'zip');
    }

    /**
     * @throws NonUniqueResultException
     */
    public function getAttachmentStreamedResponse(ContestProblem $contestProblem, int $attachmentId): StreamedResponse
    {
        /** @var ProblemAttachment|null $attachment */
        $attachment = $this->em->createQueryBuilder()
            ->from(ProblemAttachment::class, 'a')
            ->join('a.problem', 'p')
            ->join('p.contest_problems', 'cp', Join::WITH, 'cp.contest = :contest')
            ->join('a.content', 'ac')
            ->select('a', 'ac')
            ->andWhere('a.problem = :problem')
            ->andWhere('a.attachmentid = :attachmentid')
            ->setParameter('problem', $contestProblem->getProbid())
            ->setParameter('contest', $contestProblem->getContest())
            ->setParameter('attachmentid', $attachmentId)
            ->getQuery()
            ->getOneOrNullResult();
        if (!$attachment) {
            throw new NotFoundHttpException(sprintf('Problem p%d not found or not available', $contestProblem->getProbid()));
        }

        return $attachment->getStreamedResponse();
    }

    /**
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function getContestStats(Contest $contest): ContestStatus
    {
        $numSubmissions = (int)$this->em
            ->createQuery(
                'SELECT COUNT(s)
                FROM App\Entity\Submission s
                WHERE s.contest = :cid')
            ->setParameter('cid', $contest->getCid())
            ->getSingleScalarResult();
        $numQueued = (int)$this->em
            ->createQuery(
                'SELECT COUNT(s)
                FROM App\Entity\Submission s
                LEFT JOIN App\Entity\Judging j WITH (j.submission = s.submitid AND j.valid != 0)
                WHERE s.contest = :cid
                AND j.result IS NULL
                AND s.valid = 1')
            ->setParameter('cid', $contest->getCid())
            ->getSingleScalarResult();
        $numJudging = (int)$this->em
            ->createQuery(
                'SELECT COUNT(s)
                FROM App\Entity\Submission s
                LEFT JOIN App\Entity\Judging j WITH (j.submission = s.submitid)
                WHERE s.contest = :cid
                AND j.result IS NULL
                AND j.valid = 1
                AND s.valid = 1')
            ->setParameter('cid', $contest->getCid())
            ->getSingleScalarResult();
        return new ContestStatus($numSubmissions, $numQueued, $numJudging);
    }

    /**
     * @return array{'problems': ContestProblem[], 'samples': string[], 'showLimits': bool,
     *               'defaultMemoryLimit': int, 'timeFactorDiffers': bool,
     *               'stats'?: array{'numBuckets': int, 'start': float, 'end': float, 'freezeBucket': ?int,
     *                              'problems': array<array{'correct': array<array{'start': DateTime, 'end': DateTime, 'count': int}>,
     *                                                      'incorrect': array<array{'start': DateTime, 'end': DateTime, 'count': int}>}>},
     *               'teamProblemStatus'?: array<int, 'solved'|'pending'|'attempted'>}
     * @throws NonUniqueResultException
     */
    public function getTwigDataForProblemsAction(
        StatisticsService $statistics,
        ?int $teamId = null,
        bool $forJury = false
    ): array {
        // The jury previews its selected contest, also when its own team has no access to it.
        $contest            = match (true) {
            $forJury       => $this->getCurrentContest(),
            isset($teamId) => $this->getCurrentContest($teamId),
            default        => $this->getCurrentContest(onlyPublic: true),
        };
        $showLimits         = (bool)$this->config->get('show_limits_on_team_page');
        $defaultMemoryLimit = (int)$this->config->get('memory_limit');
        $timeFactorDiffers  = false;
        if ($showLimits) {
            $languages = $this->getAllowedLanguagesForContest($contest);
            $timeFactorDiffers = $this->em->createQueryBuilder()
                    ->from(Language::class, 'l')
                    ->select('COUNT(l)')
                    ->andWhere('l.timeFactor <> 1')
                    ->andWhere('l IN (:languages)')
                    ->setParameter('languages', $languages)
                    ->getQuery()
                    ->getSingleScalarResult() > 0;
        }

        $team = $teamId ? $this->em->getRepository(Team::class)->find($teamId) : null;
        $problems = [];
        $samples = [];
        $clars = [];
        if ($contest && ($forJury || $contest->getFreezeData()->started())) {
            $problems = $this->em->createQueryBuilder()
                ->from(ContestProblem::class, 'cp')
                ->join('cp.problem', 'p')
                ->leftJoin('p.testcases', 'tc')
                ->leftJoin('p.attachments', 'a')
                ->select('p', 'cp', 'a')
                ->andWhere('cp.contest = :contest')
                ->andWhere('cp.allowSubmit = 1')
                ->setParameter('contest', $contest)
                ->addOrderBy('cp.shortname')
                ->getQuery()
                ->getResult();

            $samplesData = $this->em->createQueryBuilder()
                ->from(ContestProblem::class, 'cp')
                ->join('cp.problem', 'p')
                ->leftJoin('p.testcases', 'tc')
                ->select('p.probid', 'SUM(tc.sample) AS numsamples')
                ->andWhere('cp.contest = :contest')
                ->andWhere('cp.allowSubmit = 1')
                ->setParameter('contest', $contest)
                ->groupBy('cp.problem')
                ->getQuery()
                ->getResult();

            foreach ($samplesData as $sample) {
                $samples[$sample['probid']] = $sample['numsamples'];
            }

            $raw_clars = $this->clarificationService->getQueryBuilder(
                externalContestId: $contest->getExternalid(),
                // Only clars send to all teams or just this team.
                // Even for jury/admin we don't want to show all clarifications to all teams.
                onlyForRecipientTeam: true,
                recipientTeamId: $teamId)
                ->select('clar')
                // Only clars associated with a problem.
                ->andWhere('clar.problem IS NOT NULL')
                // Only clars send from the jury.
                ->andWhere('clar.sender IS NULL')
                ->orderBy('clar.submittime', 'DESC')
                ->getQuery()
                ->getResult();

            // Group clarifications by problem id.
            foreach ($raw_clars as $clar) {
                $clars[$clar->getProblem()->getProbid()][] = $clar;
            }
        }

        $data = [
            'problems' => $problems,
            'samples' => $samples,
            'showLimits' => $showLimits,
            'showSamples' => $contest && $this->checkIfSamplesZipForContest($contest),
            'defaultMemoryLimit' => $defaultMemoryLimit,
            'timeFactorDiffers' => $timeFactorDiffers,
            'clarifications' => $clars,
            'team' => $team,
        ];

        if ($contest && $this->config->get('show_public_stats')) {
            $freezeData = new FreezeData($contest);
            // The jury always sees the verdicts, like on its scoreboard.
            $showVerdictsInFreeze = $forJury || $freezeData->showFinal(false) || $contest->getFreezetime() === null;
            $data['stats'] = $statistics->getGroupedProblemsStats(
                $contest,
                array_map(fn(ContestProblem $problem) => $problem->getProblem(), $problems),
                $showVerdictsInFreeze,
                (bool)$this->config->get('verification_required')
            );
        }

        if ($contest && $team && !empty($problems)) {
            $data['teamProblemStatus'] = $this->getTeamProblemStatus($contest, $team);
        }

        return $data;
    }

    /**
     * The status of each problem for a team, as shown on the team's own
     * scoreboard row, i.e. including its own verdicts during the freeze.
     *
     * @return array<int, 'solved'|'pending'|'attempted'> Indexed by problem ID;
     *         problems the team did not submit to are left out.
     */
    private function getTeamProblemStatus(Contest $contest, Team $team): array
    {
        /** @var ScoreCache[] $scoreCaches */
        $scoreCaches = $this->em->createQueryBuilder()
            ->from(ScoreCache::class, 's')
            ->select('s')
            ->andWhere('s.contest = :contest')
            ->andWhere('s.team = :team')
            ->setParameter('contest', $contest)
            ->setParameter('team', $team)
            ->getQuery()
            ->getResult();

        $status = [];
        foreach ($scoreCaches as $scoreCache) {
            $probid = $scoreCache->getProblem()->getProbid();
            if ($scoreCache->getIsCorrectRestricted()) {
                $status[$probid] = 'solved';
            } elseif ($scoreCache->getPendingRestricted() > 0) {
                $status[$probid] = 'pending';
            } elseif ($scoreCache->getSubmissionsRestricted() > 0) {
                $status[$probid] = 'attempted';
            }
        }
        return $status;
    }

    public function createImmutableExecutable(ZipArchive $zip): ImmutableExecutable
    {
        $propertyFile = 'domjudge-executable.ini';
        $rank = 0;
        $files = [];
        for ($idx = 0; $idx < $zip->numFiles; $idx++) {
            $filename = basename($zip->getNameIndex($idx));
            if ($filename === $propertyFile) {
                // This file is only for setting metadata of the executable,
                // see webapp/src/Controller/Jury/ExecutableController.php.
                continue;
            }

            // In doubt make files executable, but try to read it from the zip file.
            $executableBit = true;
            if ($zip->getExternalAttributesIndex($idx, $opsys, $attr)
                && $opsys==ZipArchive::OPSYS_UNIX
                && (($attr >> 16) & 0100) === 0) {
                $executableBit = false;
            }
            // As a special case force these files to be executable.
            if ($filename==='build' || $filename==='run') {
                $executableBit = true;
            }
            $executableFile = new ExecutableFile();
            $executableFile
                ->setRank($rank)
                ->setFilename($filename)
                ->setFileContent($zip->getFromIndex($idx))
                ->setIsExecutable($executableBit);
            $this->em->persist($executableFile);
            $files[] = $executableFile;
            $rank++;
        }
        $immutableExecutable = new ImmutableExecutable($files);
        $this->em->persist($immutableExecutable);
        $this->em->flush();
        return $immutableExecutable;
    }

    public function helperUnblockJudgeTasks(): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->select('j')
            ->from(Judging::class, 'j')
            ->leftJoin(JudgeTask::class, 'jt', Join::WITH, 'j.judgingid = jt.jobid')
            ->where('jt.jobid IS NULL');
    }

    public function unblockJudgeTasksForLanguage(int $langId): void
    {
        // These are all the judgings that don't have associated judgetasks yet. Check whether we unblocked them.
        $judgings = $this->helperUnblockJudgeTasks()
            ->join(Submission::class, 's', Join::WITH, 'j.submission = s.submitid')
            ->join(Language::class, 'l', Join::WITH, 's.language = l.langid')
            ->andWhere('l.langid = :langid')
            ->setParameter('langid', $langId)
            ->getQuery()
            ->getResult();
        foreach ($judgings as $judging) {
            $this->maybeCreateJudgeTasks($judging);
        }
    }

    public function unblockJudgeTasksForProblem(int $probId): void
    {
        // These are all the judgings that don't have associated judgetasks yet. Check whether we unblocked them.
        $judgings = $this->helperUnblockJudgeTasks()
            ->join(Submission::class, 's', Join::WITH, 'j.submission = s.submitid')
            ->join(Problem::class, 'p', Join::WITH, 's.problem = p.probid')
            ->andWhere('p.probid = :probid')
            ->setParameter('probid', $probId)
            ->getQuery()
            ->getResult();
        foreach ($judgings as $judging) {
            $this->maybeCreateJudgeTasks($judging);
        }
    }

    public function unblockJudgeTasksForSubmission(string $submissionId): void
    {
        // These are all the judgings that don't have associated judgetasks yet. Check whether we unblocked them.
        $judgings = $this->helperUnblockJudgeTasks()
            ->join(Submission::class, 's', Join::WITH, 'j.submission = s.submitid')
            ->andWhere('s.externalid = :submissionid')
            ->setParameter('submissionid', $submissionId)
            ->getQuery()
            ->getResult();
        foreach ($judgings as $judging) {
            $this->maybeCreateJudgeTasks($judging, JudgeTask::PRIORITY_DEFAULT, true);
        }
    }

    public function unblockJudgeTasks(): void
    {
        // These are all the judgings that don't have associated judgetasks yet. Check whether we unblocked them.
        $judgings = $this->helperUnblockJudgeTasks()
            ->getQuery()
            ->getResult();
        foreach ($judgings as $judging) {
            $this->maybeCreateJudgeTasks($judging);
        }
    }

    public function maybeCreateJudgeTasks(Judging $judging, int $priority = JudgeTask::PRIORITY_DEFAULT, bool $manualRequest = false, int $overshoot = 0, bool $valid = true): void
    {
        $submission = $judging->getSubmission();
        $problem    = $submission->getContestProblem();
        $language   = $submission->getLanguage();

        if ($submission->isImportError()) {
            return;
        }
        if (!$this->allowJudge($problem, $submission, $language, $manualRequest)) {
            return;
        }

        $this->actuallyCreateJudgetasks($priority, $judging, $overshoot, $valid);

        $team = $submission->getTeam();
        $result = $this->em->createQueryBuilder()
            ->from(QueueTask::class, 'qt')
            ->select('MAX(qt.teamPriority) AS max, COUNT(qt.judging) AS count')
            ->andWhere('qt.team = :team')
            ->andWhere('qt.priority = :priority')
            ->andWhere('qt.teamPriority >= :cutoffTeamPriority')
            ->setParameter('team', $team)
            ->setParameter('priority', $priority)
            // Only consider judgings which have been placed at most 60 virtual seconds ago.
            ->setParameter('cutoffTeamPriority', (int)$submission->getSubmittime() - 60)
            ->getQuery()
            ->getOneOrNullResult();

        // Teams that submit frequently slow down the judge queue but should not be able to starve other teams of their
        // deserved and timely judgement.
        // For every "recent" pending job in the queue by that team, add a penalty (60s). Our definition of "recent"
        // includes all submissions that have been placed at a virtual time (including penalty) more recent than 60s
        // ago. This is done in order to avoid punishing teams who submit while their submissions are stuck in the queue
        // for other reasons, for example an internal error for a problem or language.
        // To ensure that submissions will still be ordered by submission time, use at least the current maximal team
        // priority.
        // Jobs with a lower team priority are judged earlier.
        // Assume the following situation:
        // - a team submits three times at time X
        // - the team priority for the submissions are X, X+60, X+120 respectively
        // - assume that the first two submissions are judged after 5 seconds, the team submits again
        // - the new submission would get X+5+60 (since there's only one of their submissions still to be worked on),
        //   but we want to judge submissions of this team in order, so we take the current max (X+120) and add 1.
        $teamPriority = (int)(max($result['max']+1, $submission->getSubmittime() + 60*$result['count']));
        // Use a direct query to speed things up
        $this->em->getConnection()->executeQuery(
            'INSERT INTO queuetask (judgingid, priority, teamid, teampriority, starttime)
             VALUES (:judgingid, :priority, :teamid, :teampriority, null)',
            [
                'judgingid' => $judging->getJudgingid(),
                'priority' => $priority,
                'teamid' => $team->getTeamid(),
                'teampriority' => $teamPriority,
            ]
        );
    }

    public function getImmutableCompareExecutable(ContestProblem $problem): ImmutableExecutable
    {
        $executable = $problem
            ->getProblem()
            ->getCompareExecutable();
        if ($executable === null) {
            if ($this->defaultCompareExecutable === null) {
                $this->defaultCompareExecutable = $this->em
                    ->getRepository(Executable::class)
                    ->findOneBy(['execid' => $this->config->get('default_compare')]);
            }
            $executable = $this->defaultCompareExecutable;
        }
        return $executable->getImmutableExecutable();
    }

    public function getImmutableRunExecutable(ContestProblem $problem): ImmutableExecutable
    {
        $executable = $problem
            ->getProblem()
            ->getRunExecutable();
        if ($executable === null) {
            if ($this->defaultRunExecutable === null) {
                $this->defaultRunExecutable = $this->em
                    ->getRepository(Executable::class)
                    ->findOneBy(['execid' => $this->config->get('default_run')]);
            }
            $executable = $this->defaultRunExecutable;
        }
        return $executable->getImmutableExecutable();
    }

    /**
     * @return Problem[]
     */
    private function getProblemsForExecutable(Executable $executable): array
    {
        $ret = array_merge($executable->getProblemsCompare()->toArray(),
            $executable->getProblemsRun()->toArray());

        foreach (['run', 'compare'] as $type) {
            if ($executable->getExecid() == $this->config->get('default_' . $type)) {
                $ret = array_merge($ret, $this->em->getRepository(Problem::class)
                    ->findBy([$type . '_executable' => null]));
            }
        }

        return $ret;
    }

    /**
     * Restrict the given query builder to the judgings of submissions that are judged
     * with the given executable, but that did not use its current version, for example
     * because the executable was changed afterwards.
     *
     * The query builder should select judgings aliased as 'j', joined with their
     * submission aliased as 's'.
     */
    public function restrictToJudgingsWithOutdatedExecutable(
        QueryBuilder $queryBuilder,
        Executable $executable
    ): QueryBuilder {
        $type = $executable->getType();
        if ($type === 'compile') {
            $submissionField = 's.language';
            $usedBy = $this->em->createQueryBuilder()
                ->from(Language::class, 'el')
                ->select('el.langid')
                ->andWhere('el.compile_executable = :executable');
        } elseif ($type === 'compare' || $type === 'run') {
            $submissionField = 's.problem';
            $usesExecutable = sprintf('ep.%s_executable = :executable', $type);
            if ($executable->getExecid() === (string)$this->config->get('default_' . $type)) {
                // Problems without their own script use the default one.
                $usesExecutable .= sprintf(' OR ep.%s_executable IS NULL', $type);
            }
            $usedBy = $this->em->createQueryBuilder()
                ->from(Problem::class, 'ep')
                ->select('ep.probid')
                ->andWhere($usesExecutable);
            if ($type === 'compare') {
                // Interactive problems do not use a compare script, their run script compares the output.
                $usedBy->andWhere('BIT_AND(ep.types, :executableInteractiveType) = 0');
                $queryBuilder->setParameter('executableInteractiveType', Problem::TYPE_INTERACTIVE);
            }
        } else {
            // Other executables, like debug scripts, are not used for judging.
            return $queryBuilder->andWhere('1 = 0');
        }

        // All judge tasks of a judging use the same executables, so it is enough to find one that used another version.
        $judgedWithOtherVersion = $this->em->createQueryBuilder()
            ->from(JudgeTask::class, 'ejt')
            ->join(ImmutableExecutable::class, 'eie', Join::WITH,
                sprintf('eie.immutable_execid = ejt.%s_script_id', $type))
            ->select('ejt.judgetaskid')
            ->andWhere('ejt.jobid = j.judgingid')
            ->andWhere('ejt.type = :executableJudgeTaskType')
            ->andWhere('eie.hash != :executableHash');

        return $queryBuilder
            ->andWhere($queryBuilder->expr()->in($submissionField, $usedBy->getDQL()))
            ->andWhere($queryBuilder->expr()->exists($judgedWithOtherVersion->getDQL()))
            ->setParameter('executable', $executable)
            ->setParameter('executableJudgeTaskType', JudgeTaskType::JUDGING_RUN)
            ->setParameter('executableHash', $executable->getImmutableExecutable()->getHash());
    }

    /**
     * Get the URL to a route relative to the API root
     *
     * @param array<string, string> $params
     */
    public function apiRelativeUrl(string $route, array $params = []): string
    {
        $route = $this->router->generate($route, $params);
        $apiRootRoute = $this->router->generate('v4_api_root');
        $offset = str_ends_with($apiRootRoute, '/') ? 0 : 1;
        return substr($route, strlen($apiRootRoute) + $offset);
    }

    /**
     * Get asset files in the given directory ending in one of the given extensions
     *
     * @param string[] $extensions
     * @return string[]
     */
    public function getAssetFiles(string $path, array $extensions): array
    {
        $cacheKey = $path . '|' . implode(',', $extensions);
        if (isset($this->assetFilesCache[$cacheKey])) {
            return $this->assetFilesCache[$cacheKey];
        }

        $customDir = sprintf('%s/public/%s', $this->params->get('kernel.project_dir'), $path);
        if (!is_dir($customDir)) {
            return $this->assetFilesCache[$cacheKey] = [];
        }

        $results = [];
        foreach (scandir($customDir) as $file) {
            foreach ($extensions as $extension) {
                if (str_ends_with($file, '.' . $extension)) {
                    $results[] = $file;
                    break;
                }
            }
        }

        return $this->assetFilesCache[$cacheKey] = $results;
    }

    /**
     * Get the path of an asset if it exists
     *
     * @param bool $fullPath If true, get the full path. If false, get the webserver relative path
     * @param string|null $forceExtension If set, also return the asset path if it does not exist currently and use the given extension
     */
    #[AsTwigFilter('assetPath')]
    public function assetPath(?string $name, string $type, bool $fullPath = false, ?string $forceExtension = null): ?string
    {
        $prefix = $fullPath ? ($this->getDomjudgeWebappDir() . '/public/') : '';
        switch ($type) {
            case 'affiliation':
                $dir = 'images/affiliations';
                break;
            case 'team':
                $dir = 'images/teams';
                break;
            case 'contest':
                $dir = 'images/banners';
                break;
        }

        if (isset($dir)) {
            $assets = $this->getAssetFiles($dir, array_values(static::MIMETYPE_TO_EXTENSION));
            foreach (static::MIMETYPE_TO_EXTENSION as $extension) {
                if ($forceExtension === $extension || (!$forceExtension && in_array($name . '.' . $extension, $assets))) {
                    return sprintf('%s%s/%s.%s', $prefix, $dir, $name, $extension);
                }
            }
        }

        return null;
    }

    #[AsTwigFunction('globalBannerAssetPath')]
    public function globalBannerAssetPath(): ?string
    {
        // This is put in a separate method (and not as a special case in assetPath) since
        // fullAssetPath uses assetPath as well and we do not want to show the 'delete banner'
        // checkbox when a global banner has been set.
        $bannerFiles = ['images/banner.png', 'images/banner.jpg', 'images/banner.svg'];
        foreach ($bannerFiles as $bannerFile) {
            if (file_exists($this->getDomjudgeWebappDir() . '/public/' . $bannerFile)) {
                return $bannerFile;
            }
        }

        return null;
    }

    /**
     * Get the full asset path for the given entity and property.
     */
    public function fullAssetPath(AssetEntityInterface $entity, string $property, ?string $forceExtension = null): ?string
    {
        if ($entity instanceof Team && $property == 'photo') {
            return $this->assetPath($entity->getExternalid(), 'team', true, $forceExtension);
        } elseif ($entity instanceof TeamAffiliation && $property == 'logo') {
            return $this->assetPath($entity->getExternalid(), 'affiliation', true, $forceExtension);
        } elseif ($entity instanceof Contest && $property == 'banner') {
            return $this->assetPath($entity->getExternalid(), 'contest', true, $forceExtension);
        }

        return null;
    }

    public function loadTeam(string $teamId, Contest $contest): Team
    {
        $queryBuilder = $this->em->createQueryBuilder()
            ->from(Team::class, 't')
            ->select('t')
            ->leftJoin('t.categories', 'tc')
            ->leftJoin('t.contests', 'c')
            ->leftJoin('tc.contests', 'cc')
            ->andWhere('t.externalid = :team')
            ->andWhere('t.enabled = 1')
            ->setParameter('team', $teamId);

        if (!$contest->isOpenToAllTeams()) {
            $queryBuilder
                ->andWhere('c.cid = :cid OR cc.cid = :cid')
                ->setParameter('cid', $contest->getCid());
        }

        /** @var Team|null $team */
        $team = $queryBuilder->getQuery()->getOneOrNullResult();

        if (!$team) {
            throw new BadRequestHttpException(
                sprintf("Team with ID '%s' not found in contest or not enabled.", $teamId));
        }
        return $team;
    }

    public function getRunConfig(ContestProblem $problem, Submission $submission, int $overshoot = 0): string
    {
        $memoryLimit = $problem->getProblem()->getMemlimit();
        $outputLimit = $problem->getProblem()->getOutputlimit();
        if (empty($memoryLimit)) {
            $memoryLimit = $this->config->get('memory_limit');
        }
        if (empty($outputLimit)) {
            $outputLimit = $this->config->get('output_limit');
        }
        $runExecutable = $this->getImmutableRunExecutable($problem);

        return Utils::jsonEncode(
            [
                'time_limit' => $problem->getProblem()->getTimelimit() * $submission->getLanguage()->getTimeFactor(),
                'memory_limit' => $memoryLimit,
                'output_limit' => $outputLimit,
                'process_limit' => $this->config->get('process_limit'),
                'entry_point' => $submission->getEntryPoint(),
                'pass_limit' => $problem->getProblem()->getMultipassLimit(),
                'hash' => $runExecutable->getHash(),
                'overshoot' => $overshoot,
            ]
        );
    }

    public function getCompareConfig(ContestProblem $contestProblem, ?string $outputValidatorFlags = null): string
    {
        $compareExecutable = $this->getImmutableCompareExecutable($contestProblem);
        $problem = $contestProblem->getProblem();
        $outputValidatorFlags ??= $problem->getSpecialCompareArgs();
        return Utils::jsonEncode(
            [
                'script_timelimit' => $this->config->get('script_timelimit'),
                'script_memory_limit' => $this->config->get('script_memory_limit'),
                'script_filesize_limit' => $this->config->get('script_filesize_limit'),
                'compare_args' => $outputValidatorFlags,
                'combined_run_compare' => $problem->isInteractiveProblem(),
                'hash' => $compareExecutable->getHash(),
                'is_scoring_problem' => $problem->isScoringProblem(),
            ]
        );
    }

    public function getCompileConfig(Submission $submission): string
    {
        $compileExecutable = $submission->getLanguage()->getCompileExecutable()->getImmutableExecutable();
        return Utils::jsonEncode(
            [
                'script_timelimit' => $this->config->get('script_timelimit'),
                'script_memory_limit' => $this->config->get('script_memory_limit'),
                'script_filesize_limit' => $this->config->get('script_filesize_limit'),
                'language_extensions' => $submission->getLanguage()->getExtensions(),
                'filter_compiler_files' => $submission->getLanguage()->getFilterCompilerFiles(),
                'hash' => $compileExecutable->getHash(),
            ]
        );
    }

    public function getScoreboardZip(
        Request $request,
        RequestStack $requestStack,
        ?Contest $contest,
        ScoreboardService $scoreboardService,
        bool $forceUnfrozen = false
    ): StreamedResponse {
        $data = $scoreboardService->getScoreboardTwigData(
                request: $request,
                response: null,
                refreshUrl: '',
                jury: false,
                public: true,
                static: true,
                contest: $contest,
                forceUnfrozen: $forceUnfrozen
            ) + ['hide_menu' => true, 'current_contest' => $contest];

        $request = $requestStack->pop();
        // Use reflection to change the basepath property of the request, so we can detect
        // all requested and assets
        $requestReflection = new ReflectionClass($request);
        $basePathProperty  = $requestReflection->getProperty('basePath');
        $basePathProperty->setValue($request, self::SCOREBOARD_ZIP_BASE_PATH);
        $requestStack->push($request);

        $contestPage = $this->twig->render('public/scoreboard.html.twig', $data);

        // Now get all assets that are used
        $assetRegex = '|' . preg_quote(self::SCOREBOARD_ZIP_BASE_PATH, '|') . '/([/a-z0-9_\-\.]*)(\??[/a-z0-9_\-\.=]*)|i';
        preg_match_all($assetRegex, $contestPage, $assetMatches);
        $contestPage = preg_replace($assetRegex, '$1$2', $contestPage);
        // Route URLs are generated relative to the current request (which might be a nested jury route),
        // so point them to the files in the ZIP root.
        $contestPage = preg_replace('|data-submissions-url="[^"]*submissions-data\.json"|',
            'data-submissions-url="submissions-data.json"', $contestPage);
        $contestPage = preg_replace('|href="[^"]*scoreboard-category-color\.css"|',
            'href="scoreboard-category-color.css"', $contestPage);

        $zip = new ZipArchive();
        if (!($tempFilename = tempnam($this->getDomjudgeTmpDir(), "contest-"))) {
            throw new ServiceUnavailableHttpException(null, 'Could not create temporary file.');
        }

        $res = $zip->open($tempFilename, ZipArchive::OVERWRITE);
        if ($res !== true) {
            throw new ServiceUnavailableHttpException(null, 'Could not create temporary zip file.');
        }
        $zip->addFromString('index.html', $contestPage);

        $categoryColors = $this->twig->render('public/scoreboard_category_color.css.twig', $this->getScoreboardCategoryColorCss());
        $zip->addFromString('scoreboard-category-color.css', $categoryColors);

        $submissionsDataRequest  = Request::create('/public/submissions-data.json', Request::METHOD_GET);
        if ($contest !== null) {
            $submissionsDataRequest->attributes->set('_domjudge_static_scoreboard_contest', $contest);
        }
        $submissionsDataRequest->attributes->set(
            '_domjudge_static_scoreboard_force_unfrozen',
            $forceUnfrozen
        );
        $submissionsDataRequest->setSession($this->requestStack->getSession());
        /** @var JsonResponse $response */
        $response = $this->httpKernel->handle($submissionsDataRequest, HttpKernelInterface::SUB_REQUEST);
        $submissionsData = $response->getContent();
        $zip->addFromString('submissions-data.json', $submissionsData);

        $publicPath = realpath(sprintf('%s/public/', $this->projectDir));
        foreach ($assetMatches[1] as $file) {
            $filepath = realpath($publicPath . '/' . $file);
            if ($filepath === false) {
                throw new Exception("Could not find (possibly symlinked) file: " . $file . ", at: " . $publicPath);
            }
            if (!in_array(filetype($filepath), ['file', 'link'])) {
                // Ignore special filetypes
                continue;
            }
            if (!(str_starts_with($filepath, $publicPath) ||
                  str_starts_with($filepath, $this->vendorDir) ||
                  str_starts_with($filepath, $this->nodeModulesDir))
            ) {
                // Path outside of known good dirs: path traversal
                continue;
            }

            $zip->addFile($filepath, $file);
        }

        // Also copy in the webfonts
        $webfontsPath = $publicPath . '/webfonts/';
        foreach (glob($webfontsPath . '*') as $fontFile) {
            $fontName = basename($fontFile);
            $zip->addFile($fontFile, 'webfonts/' . $fontName);
        }
        $zip->close();

        return Utils::streamZipFile($tempFilename, 'scoreboard.zip');
    }

    /**
     * @return array{backgroundColors: array<string>}
     */
    public function getScoreboardCategoryColorCss(): array {
        $backgroundColors = array_map(fn($x) => ( $x->getColor() ?? '#FFFFFF' ), $this->em->getRepository(TeamCategory::class)->findAll());
        $backgroundColors = array_merge($backgroundColors, ['#FFFF99']);
        return ['backgroundColors' => $backgroundColors];
    }

    private function allowJudge(ContestProblem $problem, Submission $submission, Language $language, bool $manualRequest): bool
    {
        if (!$problem->getAllowJudge() || !$language->getAllowJudge()) {
            return false;
        }
        $evalOnDemand = false;
        // We have 2 cases, the problem picks the global value or the value is set.
        if ($problem->determineOnDemand($this->config->get('lazy_eval_results'))) {
            $evalOnDemand = true;

            // Special case, we're shadow and someone submits on our side in that case
            // we're not super lazy.
            if ($this->shadowMode() && $submission->getExternalid() === ('dj-' . $submission->getSubmitid())) {
                $evalOnDemand = false;
            }
            if ($manualRequest) {
                // When explicitly requested, judge the submission.
                $evalOnDemand = false;
            }
        }
        return !$evalOnDemand;
    }

    private function actuallyCreateJudgetasks(int $priority, Judging $judging, int $overshoot = 0, bool $valid = true): void
    {
        $submission = $judging->getSubmission();
        $problem    = $submission->getContestProblem();
        // We use a mass insert query, since that is way faster than doing a separate insert for each testcase.
        // We first insert judgetasks, then select their IDs and finally insert the judging runs.

        // Step 1: Create the template for the judgetasks.
        $compileExecutable = $submission->getLanguage()->getCompileExecutable()->getImmutableExecutable();
        $judgetaskInsertParams = [
            ':type' => JudgeTaskType::JUDGING_RUN,
            ':submitid' => $submission->getSubmitid(),
            ':priority' => $priority,
            ':valid' => $valid ? 1 : 0,
            ':jobid' => $judging->getJudgingid(),
            ':uuid' => $judging->getUuid(),
            ':compile_script_id' => $compileExecutable->getImmutableExecId(),
            ':compare_script_id' => $this->getImmutableCompareExecutable($problem)->getImmutableExecId(),
            ':run_script_id' => $this->getImmutableRunExecutable($problem)->getImmutableExecId(),
            ':compile_config' => $this->getCompileConfig($submission),
            ':run_config' => $this->getRunConfig($problem, $submission, $overshoot),
        ];
        $defaultCompareConfig = $this->getCompareConfig($problem);

        $judgetaskDefaultParamNames = array_keys($judgetaskInsertParams);

        // Step 2: Create and insert the judgetasks.

        $testcases = $problem->getProblem()->getTestcases();
        if (count($testcases) < 1) {
            throw new BadRequestHttpException("No testcases set for problem {$problem->getProbid()}");
        }
        $judgetaskInsertParts = [];
        /** @var Testcase $testcase */
        foreach ($testcases as $testcase) {
            $judgetaskInsertParts[] = sprintf(
                '(%s, :testcase_id%d, :testcase_hash%d, :compare_config%d)',
                implode(', ', $judgetaskDefaultParamNames),
                $testcase->getTestcaseid(),
                $testcase->getTestcaseid(),
                $testcase->getTestcaseid(),
            );
            $compareConfig = $defaultCompareConfig;
            if ($testcase->getTestcaseGroup() !== null) {
                $tcGroup = $testcase->getTestcaseGroup();
                if ($tcGroup->getOutputValidatorFlags() != '') {
                    $compareConfig = $this->getCompareConfig($problem, $tcGroup->getOutputValidatorFlags());
                }
            }
            $judgetaskInsertParams[':testcase_id' . $testcase->getTestcaseid()] = $testcase->getTestcaseid();
            $judgetaskInsertParams[':testcase_hash' . $testcase->getTestcaseid()] = $testcase->getTestcaseHash();
            $judgetaskInsertParams[':compare_config' . $testcase->getTestcaseid()] = $compareConfig;
        }
        $judgetaskColumns = array_map(fn(string $column) => substr($column, 1), $judgetaskDefaultParamNames);
        $judgetaskInsertQuery = sprintf(
            'INSERT INTO judgetask (%s, testcase_id, testcase_hash, compare_config) VALUES %s',
            implode(', ', $judgetaskColumns),
            implode(', ', $judgetaskInsertParts)
        );

        $judgetaskInsertParamsWithoutColon = [];
        foreach ($judgetaskInsertParams as $key => $param) {
            $key = str_replace(':', '', $key);
            $judgetaskInsertParamsWithoutColon[$key] = $param;
        }

        // Create the judge tasks exactly once: two concurrent unblockJudgeTasks() calls both
        // see a judging without them, and a second set fails on judging_run's unique key. Lock
        // the judging and re-check. The raw transaction API, because wrapInTransaction()
        // flushes, which createRejudging() avoids for speed.
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $connection->executeQuery(
                'SELECT judgingid FROM judging WHERE judgingid = :judgingid FOR UPDATE',
                ['judgingid' => $judging->getJudgingid()]
            );

            $alreadyCreated = (int)$connection->fetchOne(
                'SELECT COUNT(*) FROM judgetask WHERE jobid = :judgingid',
                ['judgingid' => $judging->getJudgingid()]
            );
            if ($alreadyCreated > 0) {
                $connection->commit();
                return;
            }

            $connection->executeQuery($judgetaskInsertQuery, $judgetaskInsertParamsWithoutColon);

            // Step 3: Insert the corresponding judging runs.
            $connection->executeQuery(
                'INSERT INTO judging_run (judgingid, judgetaskid, testcaseid)
                        SELECT :judgingid, judgetaskid, testcase_id FROM judgetask
                        WHERE jobid = :judgingid ORDER BY judgetaskid',
                ['judgingid' => $judging->getJudgingid()]
            );

            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    public function shadowMode(): bool
    {
        $contest = $this->getCurrentContest();
        return $contest !== null && $contest->isExternalSourceEnabled();
    }

    /** @return Language[] */
    public function getAllowedLanguagesForContest(?Contest $contest) : array {
        if ($contest) {
            $languages = $contest->getLanguages();
            if (!$languages->isEmpty()) {
                return $languages->toArray();
            }
        }
        return $this->em->createQueryBuilder()
            ->select('l')
            ->from(Language::class, 'l')
            ->where('l.allowSubmit = 1')
            ->getQuery()
            ->getResult();
    }

    /** @return Team[] */
    public function getTeamsForContest(?Contest $contest) : array {
        if ($contest && !$contest->isOpenToAllTeams()) {
            $contestTeams = $contest->getTeams()->toArray();
            foreach ($contest->getTeamCategories() as $category) {
                $contestTeams = array_merge($contestTeams, $category->getTeams()->toArray());
            }
            return $contestTeams;
        }
        return $this->em->createQueryBuilder()
            ->select('l')
            ->from(Team::class, 'l')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return String[]|false
     */
    public function cacherCheckNewVersion(ItemInterface $item): array|false {
        $item->expiresAfter(86400);

        $versionUrl = 'https://versions.domjudge.org';
        $options = ['http' => ['timeout' => 1, 'method' => 'GET', 'header' => "User-Agent: DOMjudge#" . $this->domjudgeInstallMethod . "/" . $this->localVersionString . "\r\n"]];
        $context = stream_context_create($options);
        $response = @file_get_contents($versionUrl, false, $context);
        if ($response === false) {
            return false;
        }
        // Assume we get a one-level unordered JSON list with the released versions e.g. ["10.0.0", "9.11.0", "12.0.12", "10.0.1"]
        $tmp_versions = json_decode($response, true);
        natsort($tmp_versions);
        return array_reverse($tmp_versions);
    }

    /**
     * Returns either the next strictly higher version or false when nothing is found/requested.
     */
    public function checkNewVersion(): string|false {
        if ($this->config->get('check_new_version', false) === UpdateStrategy::NONE) {
            return false;
        }
        // The local version is something like "x.y.z / commit hash", e.g. "8.4.0DEV/4e25adb13" for development
        // or 8.3.2 for a released version
        // In case of development we remove the commit hash for some anonymity but keep the DEV to not count those as the (possibly) released version
        $this->localVersionString = (string)strtok($this->domjudgeVersion, "/");
        $localVersion = explode(".", $this->localVersionString);
        if (count($localVersion) !== 3) {
            // Unknown version, someone might have locally modified and used their own versioning
            return false;
        }

        $cache = new FilesystemAdapter();
        try {
             $versions = $cache->get('domjudge_versions', $this->cacherCheckNewVersion(...));
        } catch (InvalidArgumentException) {
            return false;
        }

        if (!$versions) {
            return false;
        }

        preg_match("/\d+.\d+.\d+/", $this->domjudgeVersion, $matches);
        $extractedLocalVersionString = $matches[0];
        if ($this->config->get('check_new_version', false) === UpdateStrategy::INCREMENTAL) {
            /* Steer towards the nearest highest patch release first
             * So the expected path would be:
             * DJ6.0.0 -> DJ6.0.6 -> DJ6.6.0 -> DJ9.1.2 instead of
             *         -> DJ6.0.[1..6] -> DJ6.[1..6].* -> DJ[7..9].*.*
             * skipping all patch releases in between, when no patch release
             * is available, try the highest minor and otherwise the highest Major
             * instead of going to the latest release:
             * DJ6.0.0 -> DJ9.1.2
             */
            $patch = "/" . $localVersion[0] . "." . $localVersion[1] . ".\d+/";
            $minor = "/" . $localVersion[0] . ".\d+.\d+/";
            $major = "/\d+.\d+.\d+/";
            // Natural sort would let us find the lowest patch first
            $versions = array_reverse($versions);
            foreach ([$patch, $minor, $major] as $regex) {
                foreach ($versions as $release) {
                    if (preg_match($regex, $release)) {
                        if (strnatcmp($release, $extractedLocalVersionString) === 1) {
                            return $release;
                        }
                        if (strnatcmp($release, $extractedLocalVersionString) === 0 && str_contains($this->localVersionString, "DEV")) {
                            // Special case, the development version is now released
                            return $release;
                        }
                    }
                }
            }
        } elseif ($this->config->get('check_new_version', false) === UpdateStrategy::MAJOR_RELEASE) {
            /* Steer towards the latest version directly
             * So the expected path would be:
             * DJ6.0.0 -> DJ9.1.2
             * This should be safe as doctrine migrations check for upgrades regardless of current DOMjudge release
             */
            $latest = $versions[0];
            if (strnatcmp($latest, $extractedLocalVersionString) === 1) {
                return $latest;
            }
            if (strnatcmp($latest, $extractedLocalVersionString) === 0 && str_contains($this->localVersionString, "DEV")) {
                // Special case, the development version is now released
                return $latest;
            }
        }
        return false;
    }
}
