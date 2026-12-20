<?php declare(strict_types=1);

namespace App\Tests\Unit\Integration;

use App\Entity\Contest;
use App\Entity\ContestProblem;
use App\Entity\Judgehost;
use App\Entity\Judging;
use App\Entity\JudgingRun;
use App\Entity\Language;
use App\Entity\Problem;
use App\Entity\RankCache;
use App\Entity\Rejudging;
use App\Entity\ScoreboardType;
use App\Entity\Submission;
use App\Entity\Team;
use App\Entity\TeamCategory;
use App\Entity\Testcase;
use App\Entity\TestcaseContent;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\ScoreboardService;
use App\Utils\Scoreboard\Scoreboard;
use App\Utils\Scoreboard\ScoreboardMatrixItem;
use App\Utils\Scoreboard\SingleTeamScoreboard;
use App\Utils\Scoreboard\TeamScore;
use App\Utils\Utils;
use Doctrine\ORM\EntityManager;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ScoreboardIntegrationTest extends KernelTestCase
{
    final public const CONTEST_NAME = 'scoretest';
    final public const NUM_PROBLEMS = 3;
    final public const NUM_TEAMS = 3;

    private DOMJudgeService $dj;

    private ScoreboardService $ss;

    private ?EntityManager $em;

    private ConfigurationService&MockObject $config;

    private array $configValues;

    private Contest $contest;

    private ?Judgehost $judgehost;

    private Rejudging $rejudging;

    /**
     * @var Problem[]
     */
    private ?array $problems = null;

    /**
     * @var Team[]
     */
    private ?array $teams = null;

    /**
     * Testcases created on demand, indexed by problem ID.
     *
     * @var Testcase[]
     */
    private array $testcases = [];

    protected function setUp(): void
    {
        self::bootKernel();

        // Default configuration values:
        $this->configValues = [
            'verification_required'    => false,
            'compile_penalty'          => false,
            'score_in_seconds'         => false,
            'show_teams_on_scoreboard' => 0,
            'submission_rate_limit'    => [],
        ];

        $this->config = $this->createMock(ConfigurationService::class);
        $this->config->expects($this->any())
            ->method('get')
            ->with($this->isType('string'))
            ->will($this->returnCallback($this->getConfig(...)));

        $this->dj = self::getContainer()->get(DOMJudgeService::class);
        $this->em = self::getContainer()->get('doctrine')->getManager();
        $this->ss = new ScoreboardService(
            $this->em, $this->dj, $this->config,
            self::getContainer()->get(LoggerInterface::class)
        );

        // Create a contest, problems and teams for which to test the
        // scoreboard. These get deleted again in tearDown().
        $this->contest = new Contest();
        $this->contest
            ->setExternalid(self::CONTEST_NAME)
            ->setName(self::CONTEST_NAME)
            ->setShortname(self::CONTEST_NAME)
            ->setStarttimeString(date('Y').'-01-01 10:00:00 Europe/Amsterdam')
            ->setActivatetimeString('-01:00')
            ->setEndtimeString('+02:00');
        $this->em->persist($this->contest);

        $hostname = self::CONTEST_NAME.'-judgehost';
        $this->judgehost = $this->em->getRepository(Judgehost::class)
            ->findOneBy(['hostname' => $hostname]);
        if (!$this->judgehost) {
            $this->judgehost = new Judgehost();
            $this->judgehost
                ->setHostname($hostname);
            $this->em->persist($this->judgehost);
        }

        $this->rejudging = new Rejudging();
        $this->rejudging
            ->setStarttime(Utils::now())
            ->setReason(self::CONTEST_NAME);
        $this->em->persist($this->rejudging);

        $category = $this->em->getRepository(TeamCategory::class)
            ->findOneBy(['sortorder' => 0]);

        for ($i=0; $i<self::NUM_TEAMS; $i++) {
            $this->teams[$i] = new Team();
            $this->teams[$i]
                ->setName(self::CONTEST_NAME.' team '.$i)
                ->addCategory($category);
            $this->em->persist($this->teams[$i]);
        }

        for ($i=0; $i<self::NUM_PROBLEMS; $i++) {
            $letter = chr(ord('a') + $i);
            $this->problems[$i] = new Problem();
            $this->problems[$i]
                ->setName(self::CONTEST_NAME.' problem '.$letter)
                ->setTimelimit(5);

            $cp = new ContestProblem();
            $cp
                ->setShortname($letter)
                ->setProblem($this->problems[$i])
                ->setContest($this->contest);

            $this->contest->addProblem($cp);
            $this->problems[$i]->addContestProblem($cp);

            $this->em->persist($this->problems[$i]);
            $this->em->persist($cp);
        }

        $this->em->flush();
    }

    protected function tearDown(): void
    {
        // Preserve the data for inspection if a test failed.
        if (!$this->status()->isFailure() && !$this->status()->isError()) {
            $this->em->remove($this->contest);
            $this->em->remove($this->judgehost);
            $this->em->remove($this->rejudging);
            foreach ($this->teams as $team) {
                $this->em->remove($team);
            }
            foreach ($this->problems as $problem) {
                $this->em->remove($problem);
            }
        }

        $this->em->flush();

        parent::tearDown();

        $this->em->close();
        $this->em = null; // avoid memory leaks
    }

    public function testScoreboardsEmpty(): void
    {
        $this->recalcScoreCaches();

        $expected_scores = [
            [ 'team' => $this->teams[0], 'rank' => 1, 'solved' => 0, 'time' => 0 ],
            [ 'team' => $this->teams[1], 'rank' => 1, 'solved' => 0, 'time' => 0 ],
        ];

        foreach ([ false, true ] as $jury) {
            $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
            static::assertScoresMatch($expected_scores, $scoreboard);
            static::assertFTSMatch([], $scoreboard);
        }
    }

    public function testScoreboardsNoFreeze(): void
    {
        $this->contest->setFreezetimeString(null);
        $this->createDefaultSubmissions();
        $this->recalcScoreCaches();

        $expected_scores = [
            [ 'team' => $this->teams[0], 'rank' => 2, 'solved' => 0, 'time' => 0 ],
            [ 'team' => $this->teams[1], 'rank' => 1, 'solved' => 2, 'time' => 161 ],
        ];

        $expected_fts = [
            // problems[0] has earlier unjudged solution by teams[0]
            [ 'problem' => $this->problems[1], 'team' => $this->teams[1] ],
            // problems[2] solution by teams[1] is invalid
        ];

        foreach ([ false, true ] as $jury) {
            $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
            static::assertScoresMatch($expected_scores, $scoreboard);
            static::assertFTSMatch($expected_fts, $scoreboard);
        }
    }

    public function testScoreboardJuryFreeze(): void
    {
        $this->createDefaultSubmissions();
        // Scoreboard cache is recalculated below for each freeze time.

        $expected_scores = [
            [ 'team' => $this->teams[0], 'rank' => 2, 'solved' => 0, 'time' => 0 ],
            [ 'team' => $this->teams[1], 'rank' => 1, 'solved' => 2, 'time' => 161 ],
        ];

        $expected_fts = [
            // problems[0] has earlier unjudged solution by teams[0]
            [ 'problem' => $this->problems[1], 'team' => $this->teams[1] ],
            // problems[2] solution by teams[1] is invalid
        ];

        // Jury scoreboard should not depend on freeze, so test a couple.
        foreach ([ '+0:30:00', '+1:00:00', '+1:20:00' ] as $freeze) {
            $this->contest->setFreezetimeString($freeze);
            $this->recalcScoreCaches();

            $scoreboard = $this->ss->getScoreboard($this->contest, true);
            static::assertScoresMatch($expected_scores, $scoreboard);
            static::assertFTSMatch($expected_fts, $scoreboard);
        }
    }

    public function testScoreboardPublicFreeze(): void
    {
        $this->contest->setFreezetimeString('+1:10:00');
        $this->createDefaultSubmissions();
        $this->recalcScoreCaches();

        $expected_scores = [
            [ 'team' => $this->teams[0], 'rank' => 2, 'solved' => 0, 'time' => 0 ],
            [ 'team' => $this->teams[1], 'rank' => 1, 'solved' => 1, 'time' => 69 ],
        ];

        $expected_fts = [
            // problems[0] has earlier unjudged solution by teams[0]
            // problems[1] solution by teams[1] is after freeze
            // problems[2] solution by teams[1] is invalid
        ];

        $scoreboard = $this->ss->getScoreboard($this->contest, false);
        static::assertScoresMatch($expected_scores, $scoreboard);
        static::assertFTSMatch($expected_fts, $scoreboard);
    }

    public function testScoreboardReproducible(): void
    {
        $this->createDefaultSubmissions();

        $this->recalcScoreCaches();
        $first = $this->ss->getScoreboard($this->contest, false);

        $this->recalcScoreCaches();
        $second = $this->ss->getScoreboard($this->contest, false);

        # Using assertSame would be better, but doesn't work with objects.
        static::assertEquals($first, $second, 'Repeated scoreboard is equal');
    }

    public function testTeamScoreboardFreezeFTS(): void
    {
        $this->contest->setFreezetimeString('+1:10:00');
        $this->createDefaultSubmissions();
        $this->recalcScoreCaches();

        $expected_fts = [
            // problems[0] has earlier unjudged solution by teams[0]
            // problems[1] solution by teams[1] is after freeze
            // problems[2] solution by teams[1] is invalid
        ];

        $team = $this->teams[1];

        $scoreboard = $this->ss->getTeamScoreboard($this->contest, $team->getExternalid(), false);

        static::assertInstanceOf(SingleTeamScoreboard::class, $scoreboard);
        static::assertFTSMatch($expected_fts, $scoreboard);
    }

    public function testOneSingleFTS(): void
    {
        $lang = $this->em->getRepository(Language::class)->findByExternalId('c');

        $team = $this->teams[0];
        $this->createSubmission($lang, $this->problems[0], $team, 53*60+15.053, 'correct', true)
            ->getJudgings()[0]->setRejudging($this->rejudging);
        $this->createSubmission($lang, $this->problems[0], $team, 53*60+57.240, null);
        $this->createSubmission($lang, $this->problems[0], $team, 53*60+59.841, 'wrong-answer');
        $this->createSubmission($lang, $this->problems[1], $team, 61*60+00.000, 'correct', true);

        $team = $this->teams[1];
        $this->createSubmission($lang, $this->problems[0], $team, 53*60+15.054, 'correct', true);
        $this->createSubmission($lang, $this->problems[1], $team, 59*60+59.999, 'correct');

        $this->em->flush();

        $expected_fts = [
            [ 'problem' => $this->problems[0], 'team' => $this->teams[0] ],
            [ 'problem' => $this->problems[1], 'team' => $this->teams[1] ],
        ];

        foreach ([ false, true ] as $jury) {
            foreach ([ null, '+1:00:00', '+1:20:00' ] as $freeze) {
                $this->contest->setFreezetimeString($freeze);
                $this->recalcScoreCaches();

                $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
                static::assertFTSMatch($expected_fts, $scoreboard);
            }
        }
    }

    public function testFTSwithVerificationRequired(): void
    {
        $lang = $this->em->getRepository(Language::class)->findByExternalId('c');

        $team = $this->teams[0];
        $this->createSubmission($lang, $this->problems[0], $team, 53*60+15.053, 'correct', true)
            ->getJudgings()[0]->setRejudging($this->rejudging);
        $this->createSubmission($lang, $this->problems[0], $team, 53*60+57.240, null);
        $this->createSubmission($lang, $this->problems[0], $team, 53*60+59.841, 'wrong-answer');
        $this->createSubmission($lang, $this->problems[1], $team, 61*60+00.000, 'correct', true);

        $team = $this->teams[1];
        $this->createSubmission($lang, $this->problems[0], $team, 53*60+15.054, 'wrong-answer', true);
        $this->createSubmission($lang, $this->problems[1], $team, 59*60+59.999, 'correct');

        $this->setConfig('verification_required', true);

        $this->em->flush();

        $expected_fts = [
            [ 'problem' => $this->problems[0], 'team' => $this->teams[0] ],
            // problems[1] is solved by teams[0], but teams[1] has an earlier
            // unverified submission.
        ];

        foreach ([ false, true ] as $jury) {
            foreach ([ null, '+1:00:00', '+1:20:00' ] as $freeze) {
                $this->contest->setFreezetimeString($freeze);
                $this->recalcScoreCaches();

                $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
                static::assertFTSMatch($expected_fts, $scoreboard);
            }
        }
    }

    public function testFTSwithQueuedRejudging(): void
    {
        $lang = $this->em->getRepository(Language::class)->findByExternalId('c');

        $team = $this->teams[0];
        $this->createSubmission($lang, $this->problems[0], $team, 53 * 60 + 15.053, 'wrong-answer')
            ->setRejudging($this->rejudging);

        $this->createSubmission($lang, $this->problems[0], $team, 55*60+59.841, 'correct');

        $team = $this->teams[1];
        $this->createSubmission($lang, $this->problems[0], $team, 54*60+15.054, 'correct');

        $this->em->flush();
        $this->recalcScoreCaches();

        $expected_fts = [
            [ 'problem' => $this->problems[0], 'team' => $this->teams[1] ],
        ];

        foreach ([ false, true ] as $jury) {
            $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
            static::assertFTSMatch($expected_fts, $scoreboard);
        }
    }

    /**
     * Taking away a solve (here: invalidating the submission) must also
     * take it away from the rank cache, not only from the score cache.
     */
    public function testRankCacheUpdatedWhenSolveIsRemoved(): void
    {
        $lang = $this->em->getRepository(Language::class)->findByExternalId('c');

        $team = $this->teams[0];
        $submission = $this->createSubmission($lang, $this->problems[0], $team, 30*60, 'correct', true);

        $this->ss->calculateScoreRow($this->contest, $team, $this->problems[0]);
        static::assertEquals(1, $this->getRankCachePoints($team), 'Solved before invalidation');

        $submission->setValid(false);
        $this->em->flush();
        $this->ss->calculateScoreRow($this->contest, $team, $this->problems[0]);

        static::assertEquals(0, $this->getRankCachePoints($team), 'Solved after invalidation');
    }

    private function getRankCachePoints(Team $team): int
    {
        // Read directly: the entity manager may still hold stale rank cache entities.
        return (int)$this->em->getConnection()->fetchOne(
            'SELECT points_restricted FROM rankcache WHERE cid = :cid AND teamid = :teamid',
            ['cid' => $this->contest->getCid(), 'teamid' => $team->getTeamid()]
        );
    }

    /**
     * A team that solved a problem while an earlier submission of another
     * team was still pending is not first to solve. Once that earlier
     * submission is judged wrong, it has to become first to solve.
     */
    public function testFTSUpdatedWhenEarlierSubmissionIsJudgedWrong(): void
    {
        $lang = $this->em->getRepository(Language::class)->findByExternalId('c');

        $earlier = $this->createSubmission($lang, $this->problems[0], $this->teams[0], 20*60, null);
        $this->createSubmission($lang, $this->problems[0], $this->teams[1], 30*60, 'correct', true);

        $this->ss->calculateScoreRow($this->contest, $this->teams[0], $this->problems[0]);
        $this->ss->calculateScoreRow($this->contest, $this->teams[1], $this->problems[0]);
        static::assertFalse($this->isFirstToSolve($this->teams[1]), 'Blocked by pending submission');

        $judging = new Judging();
        $judging
            ->setSubmission($earlier)
            ->setContest($this->contest)
            ->setStarttime($earlier->getSubmittime() + 5)
            ->setEndtime($earlier->getSubmittime() + 10)
            ->setResult('wrong-answer');
        $this->em->persist($judging);
        $earlier->addJudging($judging);
        $this->em->flush();

        $this->ss->calculateScoreRow($this->contest, $this->teams[0], $this->problems[0]);
        static::assertTrue($this->isFirstToSolve($this->teams[1]), 'First after earlier judged wrong');
    }

    /**
     * Invalidating the earliest solve makes the next solver first to solve.
     */
    public function testFTSUpdatedWhenEarlierSolveIsInvalidated(): void
    {
        $lang = $this->em->getRepository(Language::class)->findByExternalId('c');

        $earlier = $this->createSubmission($lang, $this->problems[0], $this->teams[0], 20*60, 'correct', true);
        $this->createSubmission($lang, $this->problems[0], $this->teams[1], 30*60, 'correct', true);

        $this->ss->calculateScoreRow($this->contest, $this->teams[0], $this->problems[0]);
        $this->ss->calculateScoreRow($this->contest, $this->teams[1], $this->problems[0]);
        static::assertTrue($this->isFirstToSolve($this->teams[0]));
        static::assertFalse($this->isFirstToSolve($this->teams[1]));

        $earlier->setValid(false);
        $this->em->flush();
        $this->ss->calculateScoreRow($this->contest, $this->teams[0], $this->problems[0]);

        static::assertFalse($this->isFirstToSolve($this->teams[0]));
        static::assertTrue($this->isFirstToSolve($this->teams[1]));
    }

    private function isFirstToSolve(Team $team): bool
    {
        return (bool)$this->em->getConnection()->fetchOne(
            'SELECT is_first_to_solve FROM scorecache WHERE cid = :cid AND teamid = :teamid AND probid = :probid',
            [
                'cid' => $this->contest->getCid(),
                'teamid' => $team->getTeamid(),
                'probid' => $this->problems[0]->getProbid(),
            ]
        );
    }

    /**
     * Test that delaying the contest start (disabling start time) doesn't cause
     * negative score key values when a jury test submission exists before the start time.
     * Regression test for https://github.com/DOMjudge/domjudge/issues/3417
     */
    public function testDelayedContestStart(): void
    {
        $lang = $this->em->getRepository(Language::class)->findByExternalId('cpp');

        // Submit before the contest start time (negative contest time).
        $team = $this->teams[0];
        $this->createSubmission($lang, $this->problems[0], $team, -7*60, 'correct');

        // Delay the contest start.
        $this->contest->setStarttimeEnabled(false);
        $this->em->flush();

        // This should not throw "No negative values allowed in score key element".
        $this->recalcScoreCaches();

        $scoreboard = $this->ss->getScoreboard($this->contest, true);
        $scores = $scoreboard->getScores();
        $score = $scores[$team->getTeamid()];
        static::assertEquals(1, $score->numPoints, 'Team should have solved 1 problem');
        static::assertEquals(0, $score->totalTime, 'Solve time should be capped to 0');
    }

    public function testRefreshCacheStoresOnlyActiveRows(): void
    {
        $connection = $this->em->getConnection();
        $cid = $this->contest->getCid();

        $this->recalcScoreCaches();
        static::assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM scorecache WHERE cid = :cid', ['cid' => $cid]));
        static::assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM rankcache WHERE cid = :cid', ['cid' => $cid]));

        $this->createDefaultSubmissions();
        $this->recalcScoreCaches();

        // Only the 4 (team, problem) pairs with valid submissions get scorecache rows,
        // and only team 1 (the sole team with a solve) gets a rankcache row.
        static::assertSame(4, (int)$connection->fetchOne('SELECT COUNT(*) FROM scorecache WHERE cid = :cid', ['cid' => $cid]));
        static::assertSame(
            [$this->teams[1]->getTeamid()],
            array_map('intval', $connection->fetchFirstColumn('SELECT teamid FROM rankcache WHERE cid = :cid', ['cid' => $cid]))
        );
    }

    /**
     * Test that with the runtime tiebreaker enabled, teams are ranked by total runtime
     * instead of by penalty time.
     * Regression test for https://github.com/DOMjudge/domjudge/issues/3680
     */
    public function testRuntimeAsScoreTiebreaker(): void
    {
        $this->contest->setRuntimeAsScoreTiebreaker(true);
        $this->createRuntimeSubmissions();
        $this->recalcScoreCaches();

        // Teams 1 and 2 are slower to solve than team 0, but their solution is faster,
        // so they should be ranked above team 0. They have an equal runtime, so they tie.
        $expected_scores = [
            [ 'team' => $this->teams[0], 'rank' => 3, 'solved' => 1, 'time' => 10, 'runtime' => 3000 ],
            [ 'team' => $this->teams[1], 'rank' => 1, 'solved' => 1, 'time' => 50, 'runtime' => 1000 ],
            [ 'team' => $this->teams[2], 'rank' => 1, 'solved' => 1, 'time' => 80, 'runtime' => 1000 ],
        ];

        foreach ([ false, true ] as $jury) {
            $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
            static::assertScoresMatch($expected_scores, $scoreboard);
            static::assertEquals(3, $this->ss->calculateTeamRank($this->contest, $this->teams[0], null, $jury));
            static::assertEquals(1, $this->ss->calculateTeamRank($this->contest, $this->teams[1], null, $jury));
            static::assertEquals(1, $this->ss->calculateTeamRank($this->contest, $this->teams[2], null, $jury));
        }
    }

    public function testAtcoderWrongSubmissionsAfterAcceptanceDoNotAddPenalty(): void
    {
        $this->setConfig('score_in_seconds', true);
        $this->contest
            ->setScoreboardType(ScoreboardType::ATCODER)
            ->setPenaltyTime(1);

        $lang = $this->em->getRepository(Language::class)->findByExternalId('cpp');
        $this->createSubmission($lang, $this->problems[0], $this->teams[0], 5 * 60, 'correct');
        $this->createSubmission($lang, $this->problems[0], $this->teams[0], 8 * 60, 'wrong-answer');
        $this->createSubmission($lang, $this->problems[0], $this->teams[0], 9 * 60, 'correct');
        $this->createSubmission($lang, $this->problems[0], $this->teams[1], 5 * 60, 'correct');
        $this->recalcScoreCaches();

        $scoreboard = $this->ss->getScoreboard($this->contest, true);
        $acceptedAfterWrongId = $this->teams[0]->getTeamid();
        $comparisonTeamId = $this->teams[1]->getTeamid();
        $problemId = $this->problems[0]->getProbid();

        self::assertSame(300, $scoreboard->getScores()[$acceptedAfterWrongId]->totalTime);
        self::assertSame(1, $scoreboard->getMatrix()[$acceptedAfterWrongId][$problemId]->numSubmissions);
        self::assertSame(
            $scoreboard->getScores()[$comparisonTeamId]->totalTime,
            $scoreboard->getScores()[$acceptedAfterWrongId]->totalTime
        );
        self::assertSame(
            $scoreboard->getScores()[$comparisonTeamId]->rank,
            $scoreboard->getScores()[$acceptedAfterWrongId]->rank
        );
    }

    public function testAtcoderScoreboardOrdering(): void
    {
        $this->contest
            ->setScoreboardType(ScoreboardType::ATCODER)
            ->setPenaltyTime(1)
            ->setRuntimeAsScoreTiebreaker(true);
        $this->teams[2]->setPenalty(3);

        $lang = $this->em->getRepository(Language::class)->findByExternalId('cpp');
        $this->createSubmissionWithRuntime($lang, $this->problems[0], $this->teams[0], 5 * 60 + 20, 3.0);
        $this->createSubmissionWithRuntime($lang, $this->problems[1], $this->teams[0], 10 * 60, 3.0);

        $this->createSubmissionWithRuntime($lang, $this->problems[0], $this->teams[1], 1 * 60, 1.0);
        $this->createSubmission($lang, $this->problems[1], $this->teams[1], 8 * 60, 'wrong-answer');
        $this->createSubmissionWithRuntime($lang, $this->problems[1], $this->teams[1], 9 * 60 + 30, 1.0);

        $this->createSubmissionWithRuntime($lang, $this->problems[0], $this->teams[2], 1 * 60, 5.0);
        $this->createSubmissionWithRuntime($lang, $this->problems[1], $this->teams[2], 8 * 60, 5.0);
        $this->recalcScoreCaches();

        $expectedScores = [
            ['team' => $this->teams[0], 'rank' => 1, 'solved' => 2, 'time' => 10, 'runtime' => 6000],
            ['team' => $this->teams[1], 'rank' => 1, 'solved' => 2, 'time' => 10, 'runtime' => 2000],
            ['team' => $this->teams[2], 'rank' => 3, 'solved' => 2, 'time' => 11, 'runtime' => 10000],
        ];
        foreach ([false, true] as $jury) {
            $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
            static::assertScoresMatch($expectedScores, $scoreboard);
            // The matrix keeps the raw solve time in seconds; the scoreboard
            // template applies the configured resolution when rendering it.
            static::assertEquals(
                320,
                $scoreboard->getMatrix()[$this->teams[0]->getTeamid()][$this->problems[0]->getProbid()]->time
            );
        }
    }

    public function testAtcoderScoreboardOrderingInSeconds(): void
    {
        $this->setConfig('score_in_seconds', true);
        $this->contest
            ->setScoreboardType(ScoreboardType::ATCODER)
            ->setPenaltyTime(1)
            ->setRuntimeAsScoreTiebreaker(true);
        $this->teams[2]->setPenalty(3);

        $lang = $this->em->getRepository(Language::class)->findByExternalId('cpp');
        $this->createSubmission($lang, $this->problems[0], $this->teams[0], 5 * 60 + 20, 'correct');
        $this->createSubmission($lang, $this->problems[1], $this->teams[0], 10 * 60, 'correct');

        $this->createSubmission($lang, $this->problems[0], $this->teams[1], 1 * 60, 'correct');
        $this->createSubmission($lang, $this->problems[1], $this->teams[1], 8 * 60, 'wrong-answer');
        $this->createSubmission($lang, $this->problems[1], $this->teams[1], 9 * 60 + 30, 'correct');

        $this->createSubmission($lang, $this->problems[0], $this->teams[2], 1 * 60, 'correct');
        $this->createSubmission($lang, $this->problems[1], $this->teams[2], 8 * 60, 'correct');
        $this->recalcScoreCaches();

        $expectedScores = [
            ['team' => $this->teams[0], 'rank' => 1, 'solved' => 2, 'time' => 600],
            ['team' => $this->teams[1], 'rank' => 2, 'solved' => 2, 'time' => 630],
            ['team' => $this->teams[2], 'rank' => 3, 'solved' => 2, 'time' => 660],
        ];
        foreach ([false, true] as $jury) {
            $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
            static::assertScoresMatch($expectedScores, $scoreboard);
            static::assertEquals(
                320,
                $scoreboard->getMatrix()[$this->teams[0]->getTeamid()][$this->problems[0]->getProbid()]->time
            );
        }
    }

    public function testAtcoderScoreboardFreezeUsesAudienceSpecificScores(): void
    {
        $this->contest
            ->setScoreboardType(ScoreboardType::ATCODER)
            ->setFreezetimeString('+00:05:00');

        $lang = $this->em->getRepository(Language::class)->findByExternalId('cpp');
        $this->createSubmission($lang, $this->problems[0], $this->teams[0], 3 * 60, 'correct');
        $this->createSubmission($lang, $this->problems[0], $this->teams[1], 4 * 60, 'correct');
        $this->createSubmission($lang, $this->problems[1], $this->teams[1], 6 * 60, 'correct');
        $this->recalcScoreCaches();

        $publicScoreboard = $this->ss->getScoreboard($this->contest, false);
        $juryScoreboard = $this->ss->getScoreboard($this->contest, true);

        self::assertSame(1, $publicScoreboard->getScores()[$this->teams[0]->getTeamid()]->rank);
        self::assertSame(2, $publicScoreboard->getScores()[$this->teams[1]->getTeamid()]->rank);
        self::assertSame(1, $juryScoreboard->getScores()[$this->teams[1]->getTeamid()]->rank);
        self::assertSame(2, $juryScoreboard->getScores()[$this->teams[0]->getTeamid()]->rank);
    }

    /**
     * Test that toggling the runtime tiebreaker rebuilds the sort keys of all teams,
     * not just of the teams that get a new submission afterwards.
     */
    public function testRuntimeTiebreakerToggleRefreshesRankCache(): void
    {
        $this->createRuntimeSubmissions();
        $this->recalcScoreCaches();

        // Without the tiebreaker, the team solving first ranks first.
        $expected_scores = [
            [ 'team' => $this->teams[0], 'rank' => 1, 'solved' => 1, 'time' => 10, 'runtime' => 3000 ],
            [ 'team' => $this->teams[1], 'rank' => 2, 'solved' => 1, 'time' => 50, 'runtime' => 1000 ],
            [ 'team' => $this->teams[2], 'rank' => 3, 'solved' => 1, 'time' => 80, 'runtime' => 1000 ],
        ];
        static::assertScoresMatch($expected_scores, $this->ss->getScoreboard($this->contest, true));

        // Enable the tiebreaker and only refresh the rank cache, as the contest edit/toggle does.
        $this->contest->setRuntimeAsScoreTiebreaker(true);
        $this->em->flush();
        $this->ss->refreshRankCache($this->contest);

        // updateRankCache writes with a raw query, so the rank cache entities that the scoreboard
        // above loaded are stale in this entity manager. A next request would not see them at all.
        foreach ($this->em->getRepository(RankCache::class)->findBy(['contest' => $this->contest]) as $rankCache) {
            $this->em->refresh($rankCache);
        }

        $expected_scores = [
            [ 'team' => $this->teams[0], 'rank' => 3, 'solved' => 1, 'time' => 10, 'runtime' => 3000 ],
            [ 'team' => $this->teams[1], 'rank' => 1, 'solved' => 1, 'time' => 50, 'runtime' => 1000 ],
            [ 'team' => $this->teams[2], 'rank' => 1, 'solved' => 1, 'time' => 80, 'runtime' => 1000 ],
        ];
        static::assertScoresMatch($expected_scores, $this->ss->getScoreboard($this->contest, true));
    }

    /**
     * Let all teams solve the first problem: team 0 solves it early but slowly, teams 1 and 2
     * solve it late but equally fast. Penalty time and runtime thus order the teams differently.
     */
    protected function createRuntimeSubmissions(): void
    {
        $lang = $this->em->getRepository(Language::class)->findByExternalId('cpp');

        $this->createSubmissionWithRuntime($lang, $this->problems[0], $this->teams[0], 10*60, 3.0);
        $this->createSubmissionWithRuntime($lang, $this->problems[0], $this->teams[1], 50*60, 1.0);
        $this->createSubmissionWithRuntime($lang, $this->problems[0], $this->teams[2], 80*60, 1.0);
    }

    protected function createSubmissionWithRuntime(
        Language $language,
        Problem $problem,
        Team $team,
        float $contest_time_seconds,
        float $runtime_seconds
    ): Submission {
        $submission = $this->createSubmission($language, $problem, $team, $contest_time_seconds, 'correct');

        $judging = $submission->getJudgings()->first();
        $run = new JudgingRun();
        $run
            ->setJudging($judging)
            ->setTestcase($this->getTestcase($problem))
            ->setRunresult('correct')
            ->setRuntime($runtime_seconds)
            ->setEndtime($submission->getSubmittime() + 10);
        $this->em->persist($run);
        $judging->addRun($run);

        $this->em->flush();

        return $submission;
    }

    protected function getTestcase(Problem $problem): Testcase
    {
        $probId = $problem->getProbid();
        if (!isset($this->testcases[$probId])) {
            $content = new TestcaseContent();
            $content
                ->setInput('input')
                ->setOutput('output');
            $this->em->persist($content);

            $testcase = new Testcase();
            $testcase
                ->setContent($content)
                ->setProblem($problem)
                ->setRank(1)
                ->setDescription('runtime testcase')
                ->setMd5sumInput(md5('input'))
                ->setMd5sumOutput(md5('output'));
            $this->em->persist($testcase);
            $problem->addTestcase($testcase);

            $this->em->flush();
            $this->testcases[$probId] = $testcase;
        }

        return $this->testcases[$probId];
    }

    /**
     * With verification required, a faster correct submission that has not been
     * verified yet must not reduce the team's recorded runtime until verified.
     */
    public function testUnverifiedRuntimeImprovementIsHidden(): void
    {
        $this->setConfig('verification_required', true);
        $lang = $this->em->getRepository(Language::class)->findByExternalId('cpp');
        $team = $this->teams[0];
        $problem = $this->problems[0];

        $content = (new TestcaseContent())->setInput('in')->setOutput('out');
        $this->em->persist($content);
        $testcase = (new Testcase())
            ->setContent($content)
            ->setProblem($problem)
            ->setRank(1)
            ->setDescription('tc')
            ->setMd5sumInput(md5('in'))
            ->setMd5sumOutput(md5('out'));
        $this->em->persist($testcase);
        $problem->addTestcase($testcase);
        $this->em->flush();

        $addRun = function (Submission $submission, float $runtime) use ($testcase): Judging {
            /** @var Judging $judging */
            $judging = $submission->getJudgings()->first();
            $run = (new JudgingRun())
                ->setJudging($judging)
                ->setTestcase($testcase)
                ->setRunresult('correct')
                ->setRuntime($runtime)
                ->setEndtime($submission->getSubmittime() + 10);
            $this->em->persist($run);
            $judging->addRun($run);
            $this->em->flush();
            return $judging;
        };

        // First submission: verified AC in 3.0s.
        $sub1 = $this->createSubmission($lang, $problem, $team, 10*60, 'correct', true);
        $addRun($sub1, 3.0);

        // Second submission: unverified AC in 1.0s.
        $sub2 = $this->createSubmission($lang, $problem, $team, 20*60, 'correct', false);
        $judging2 = $addRun($sub2, 1.0);

        $this->ss->calculateScoreRow($this->contest, $team, $problem);

        foreach ([false, true] as $jury) {
            $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
            static::assertSame(3000, $scoreboard->getScores()[$team->getTeamid()]->totalRuntime);
        }

        // Once verified, recalculating the score row updates both scorecache and rankcache runtime to 1000ms.
        $judging2->setVerified(true)->setJuryMember('verifier');
        $this->em->flush();
        $this->ss->calculateScoreRow($this->contest, $team, $problem);

        foreach ($this->em->getRepository(RankCache::class)->findBy(['contest' => $this->contest]) as $rankCache) {
            $this->em->refresh($rankCache);
        }

        foreach ([false, true] as $jury) {
            $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
            static::assertSame(1000, $scoreboard->getScores()[$team->getTeamid()]->totalRuntime);
        }
    }

    /**
     * Solving a first problem during the freeze creates a rankcache row whose
     * public sort key represents 0 solved problems. That must not make the team
     * jump ahead of (or break ties with) other 0-solve teams without a rankcache
     * row on the public scoreboard.
     */
    public function testFreezeSolveDoesNotLeakViaPublicRankOrOrder(): void
    {
        $this->contest->setFreezetimeString('+1:00:00');
        $this->em->flush();

        $lang = $this->em->getRepository(Language::class)->findByExternalId('cpp');

        // Team 0 submits a wrong answer during the freeze (no rankcache row created).
        $this->createSubmission($lang, $this->problems[0], $this->teams[0], 65*60, 'wrong-answer');
        $this->ss->calculateScoreRow($this->contest, $this->teams[0], $this->problems[0]);

        // Team 2 (alphabetically last) solves problem 0 during the freeze (creates a rankcache row).
        $this->createSubmission($lang, $this->problems[0], $this->teams[2], 70*60, 'correct');
        $this->ss->calculateScoreRow($this->contest, $this->teams[2], $this->problems[0]);

        $testTeamIds = array_map(static fn(Team $t) => $t->getTeamid(), $this->teams);

        // Public scoreboard: all three teams must tie at rank 1 in alphabetical order (0, 1, 2).
        $publicScoreboard = $this->ss->getScoreboard($this->contest, false);
        static::assertSame(
            $testTeamIds,
            array_values(array_intersect(array_keys($publicScoreboard->getScores()), $testTeamIds))
        );
        static::assertScoresMatch([
            ['team' => $this->teams[0], 'rank' => 1, 'solved' => 0, 'time' => 0],
            ['team' => $this->teams[1], 'rank' => 1, 'solved' => 0, 'time' => 0],
            ['team' => $this->teams[2], 'rank' => 1, 'solved' => 0, 'time' => 0],
        ], $publicScoreboard);
        foreach ($this->teams as $t) {
            static::assertSame(1, $this->ss->calculateTeamRank($this->contest, $t, null, false));
        }

        // Jury scoreboard: team 2 is rank 1, while teams 0 and 1 tie at rank 2.
        $juryScoreboard = $this->ss->getScoreboard($this->contest, true);
        static::assertSame(
            [
                $this->teams[2]->getTeamid(),
                $this->teams[0]->getTeamid(),
                $this->teams[1]->getTeamid(),
            ],
            array_values(array_intersect(array_keys($juryScoreboard->getScores()), $testTeamIds))
        );
        static::assertScoresMatch([
            ['team' => $this->teams[2], 'rank' => 1, 'solved' => 1, 'time' => 70],
            ['team' => $this->teams[0], 'rank' => 2, 'solved' => 0, 'time' => 0],
            ['team' => $this->teams[1], 'rank' => 2, 'solved' => 0, 'time' => 0],
        ], $juryScoreboard);
        static::assertSame(1, $this->ss->calculateTeamRank($this->contest, $this->teams[2], null, true));
        static::assertSame(2, $this->ss->calculateTeamRank($this->contest, $this->teams[0], null, true));
        static::assertSame(2, $this->ss->calculateTeamRank($this->contest, $this->teams[1], null, true));
    }

    /**
     * A newly added 0-solve team without a rankcache row must tie with 0-solve
     * teams that already received rankcache rows from an earlier cache refresh.
     */
    public function testNewZeroSolveTeamTiesWithCachedZeroSolveTeams(): void
    {
        $this->recalcScoreCaches();

        $category = $this->em->getRepository(TeamCategory::class)->findOneBy(['sortorder' => 0]);
        $newTeam = (new Team())
            ->setName(self::CONTEST_NAME . ' team -aaa')
            ->addCategory($category);
        $this->em->persist($newTeam);
        $this->em->flush();
        $this->teams[] = $newTeam;

        $expectedOrder = [
            $newTeam->getTeamid(),
            $this->teams[0]->getTeamid(),
            $this->teams[1]->getTeamid(),
            $this->teams[2]->getTeamid(),
        ];

        foreach ([false, true] as $jury) {
            $scoreboard = $this->ss->getScoreboard($this->contest, $jury);
            static::assertSame(
                $expectedOrder,
                array_values(array_intersect(array_keys($scoreboard->getScores()), $expectedOrder))
            );
            foreach ($this->teams as $t) {
                static::assertSame(1, $scoreboard->getScores()[$t->getTeamid()]->rank);
                static::assertSame(1, $this->ss->calculateTeamRank($this->contest, $t, null, $jury));
            }
        }
    }

    /**
     * With runtime_as_score_tiebreaker enabled, teams without a rankcache row
     * must still tie on the public scoreboard with teams that solved during freeze.
     */
    public function testFreezeSolveDoesNotLeakWithRuntimeTiebreaker(): void
    {
        $this->contest->setRuntimeAsScoreTiebreaker(true);
        $this->contest->setFreezetimeString('+1:00:00');
        $this->em->flush();

        $lang = $this->em->getRepository(Language::class)->findByExternalId('cpp');

        // Team 2 (alphabetically last) solves problem 0 during the freeze (creates a rankcache row).
        $this->createSubmissionWithRuntime($lang, $this->problems[0], $this->teams[2], 70*60, 1.0);
        $this->ss->calculateScoreRow($this->contest, $this->teams[2], $this->problems[0]);

        $testTeamIds = array_map(static fn(Team $t) => $t->getTeamid(), $this->teams);

        $publicScoreboard = $this->ss->getScoreboard($this->contest, false);
        static::assertSame(
            $testTeamIds,
            array_values(array_intersect(array_keys($publicScoreboard->getScores()), $testTeamIds))
        );
        static::assertScoresMatch([
            ['team' => $this->teams[0], 'rank' => 1, 'solved' => 0, 'time' => 0],
            ['team' => $this->teams[1], 'rank' => 1, 'solved' => 0, 'time' => 0],
            ['team' => $this->teams[2], 'rank' => 1, 'solved' => 0, 'time' => 0],
        ], $publicScoreboard);
        foreach ($this->teams as $t) {
            static::assertSame(1, $this->ss->calculateTeamRank($this->contest, $t, null, false));
        }
    }

    protected function assertScoresMatch(array $expected_scores, Scoreboard $scoreboard): void
    {
        $scores = $scoreboard->getScores();

        foreach ($expected_scores as $row) {
            $team = $row['team'];
            $name = $team->getEffectiveName();

            $score = $scores[$team->getTeamid()];
            static::assertInstanceOf(TeamScore::class, $score);

            static::assertEquals($row['rank'], $score->rank, "Rank for '$name'");
            static::assertEquals($row['solved'], $score->numPoints, "# solved for '$name'");
            static::assertEquals($row['time'], $score->totalTime, "Total time for '$name'");
            if (isset($row['runtime'])) {
                static::assertEquals($row['runtime'], $score->totalRuntime, "Total runtime for '$name'");
            }
        }
    }

    protected function assertFTSMatch(array $expected_fts, Scoreboard $scoreboard): void
    {
        $matrix = $scoreboard->getMatrix();
        $teams = [];
        $probs = [];
        foreach ($scoreboard->getTeamsInDescendingOrder() as $team) {
            $teams[$team->getTeamid()] = $team;
        }
        foreach ($scoreboard->getProblems() as $prob) {
            $probs[$prob->getProbid()] = $prob;
        }

        $fts_probid2teamid = [];
        foreach ($expected_fts as $row) {
            $fts_probid2teamid[$row['problem']->getProbid()] = $row['team']->getTeamid();
        }

        foreach ($matrix as $teamid => $row) {
            $teamname = $teams[$teamid]->getEffectiveName();
            foreach ($row as $probid => $item) {
                $probname = $probs[$probid]->getShortname();

                static::assertInstanceOf(ScoreboardMatrixItem::class, $item);

                $expected = (@$fts_probid2teamid[$probid] === $teamid);
                static::assertEquals($expected, $item->isFirst,
                                    "Check FTS matches for team $teamname, problem $probname");
            }
        }
    }

    protected function recalcScoreCaches(): void
    {
        $this->em->flush();
        $this->ss->refreshCache($this->contest);
    }

    protected function createDefaultSubmissions(): void
    {
        $lang = $this->em->getRepository(Language::class)->findByExternalId('cpp');

        $team = $this->teams[0];
        $this->createSubmission($lang, $this->problems[0], $team, 53*60+15.053, 'no-output');
        $this->createSubmission($lang, $this->problems[0], $team, 53*60+57.240, null);

        $team = $this->teams[1];
        $this->createSubmission($lang, $this->problems[0], $team, 61*60+00.000, 'compiler-error');
        $this->createSubmission($lang, $this->problems[0], $team, 69*60+00.000, 'correct');
        $this->createSubmission($lang, $this->problems[0], $team, 72*60+07.824, 'wrong-answer');
        $this->createSubmission($lang, $this->problems[1], $team, 72*60+39.733, 'wrong-answer');
        $this->createSubmission($lang, $this->problems[1], $team, 72*60+59.999, 'correct');
        $this->createSubmission($lang, $this->problems[1], $team, 79*60+00.000, 'wrong-answer');
        $this->createSubmission($lang, $this->problems[2], $team, 84*60+42, null);
        $this->createSubmission($lang, $this->problems[2], $team, 85*60+42, 'correct')
            ->setValid(false);

        // No submissions for $this->teams[2]
    }

    protected function createSubmission(
        Language $language,
        Problem $problem,
        Team $team,
        float $contest_time_seconds,
        ?string $verdict,
        bool $verified = false
    ): Submission {
        $cp = $this->em->getRepository(ContestProblem::class)->find(
            [ 'contest' => $this->contest, 'problem' => $problem ]
        );
        $submittime = $this->contest->getStarttime()+$contest_time_seconds;

        $submission = new Submission();
        $submission
            ->setContestProblem($cp)
            ->setLanguage($language)
            ->setTeam($team)
            ->setSubmittime($submittime);
        $this->em->persist($submission);

        if ($verdict!==null) {
            $judging = new Judging();
            $judging
                ->setSubmission($submission)
                ->setContest($this->contest)
                ->setStarttime($submittime + 5)
                ->setEndtime($submittime + 10)
                ->setResult($verdict);

            if ($verified) {
                $judging
                    ->setVerified(true)
                    ->setJuryMember(self::CONTEST_NAME.'-auto-verifier');
            }
            $this->em->persist($judging);

            $submission->addJudging($judging);
        }

        $this->em->flush();

        return $submission;
    }

    public function setConfig(string $name, mixed $value): void
    {
        $this->configValues[$name] = $value;
    }

    public function getConfig(string $name): mixed
    {
        if (!array_key_exists($name, $this->configValues)) {
            throw new Exception("No configuration value set for '$name'");
        }

        return $this->configValues[$name];
    }
}
