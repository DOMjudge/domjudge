<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\API;

use App\Entity\Contest;
use App\Entity\InternalError;
use App\Entity\JudgeTask;
use App\Entity\Judgehost;
use App\Entity\Judging;
use App\Entity\JudgingRun;
use App\Entity\JudgingRunPass;
use App\Entity\Problem;
use App\Entity\QueueTask;
use App\Entity\Rejudging;
use App\Entity\Submission;
use App\Entity\SubmissionSource;
use App\Entity\Team;
use App\Entity\Version;
use App\Service\RejudgingService;
use App\Service\SubmissionService;
use App\Tests\StatementHook\StatementHookMiddleware;
use App\Tests\Unit\BaseTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Drives the judgehosts API the way a judgedaemon does: register, fetch work, report compile
 * output and run results, report an internal error, report tool versions.
 *
 * These endpoints take form-encoded parameters rather than JSON, so this class talks to the
 * client directly instead of through the JSON helpers in API\BaseTestCase.
 */
class JudgehostWorkflowTest extends BaseTestCase
{
    private const HOSTNAME = 'test-judgehost';

    private ?string $judgehostPassword = null;

    protected function setUp(): void
    {
        parent::setUp();

        // fetch-work hands out the globally highest-priority queue task, so a database that
        // already has queued work would hand these tests somebody else's job.
        $this->em()->getConnection()->executeStatement('DELETE FROM queuetask');
    }

    protected function tearDown(): void
    {
        StatementHookMiddleware::reset();

        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        // Fetched per call: the kernel is rebooted between requests, so an instance cached in
        // setUp() would belong to a stale container.
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * An entity manager with an empty identity map: entities loaded before a request are stale
     * once the request has written through its own manager.
     */
    private function freshEm(): EntityManagerInterface
    {
        $em = $this->em();
        $em->clear();

        return $em;
    }

    /**
     * The judgehost user's password lives in etc/restapi.secret, as the fourth field of the
     * first non-comment line. This mirrors DataFixtures\DefaultData\UserFixture.
     */
    private function judgehostPassword(): string
    {
        if ($this->judgehostPassword !== null) {
            return $this->judgehostPassword;
        }

        $file = sprintf('%s/restapi.secret', static::getContainer()->getParameter('domjudge.etcdir'));
        foreach (file($file) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $items = preg_split('/\s+/', $line);
            if (count($items) === 4) {
                return $this->judgehostPassword = $items[3];
            }
        }

        throw new Exception("Could not read the judgehost password from $file");
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function request(string $method, string $uri, array $parameters = [], int $expectedStatus = 200): mixed
    {
        $this->client->request($method, '/api' . $uri, $parameters, [], [
            'PHP_AUTH_USER' => 'judgehost',
            'PHP_AUTH_PW' => $this->judgehostPassword(),
        ]);

        $response = $this->client->getResponse();
        self::assertSame($expectedStatus, $response->getStatusCode(), (string)$response->getContent());

        return json_decode((string)$response->getContent(), true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function registerJudgehost(string $hostname = self::HOSTNAME): array
    {
        return (array)$this->request('POST', '/judgehosts', ['hostname' => $hostname]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchWork(string $hostname = self::HOSTNAME, ?int $maxBatchSize = null): array
    {
        $params = ['hostname' => $hostname];
        if ($maxBatchSize !== null) {
            $params['max_batchsize'] = $maxBatchSize;
        }
        return (array)$this->request(
            'POST',
            '/judgehosts/fetch-work',
            $params,
        );
    }

    private function addSubmission(string $team = 'DOMjudge', string $problem = 'hello'): Submission
    {
        $em = $this->em();
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $teamEntity = $em->getRepository(Team::class)->findOneBy(['name' => $team]);
        $problemEntity = $em->getRepository(Problem::class)->findOneBy(['externalid' => $problem]);

        $message = null;
        return self::getContainer()->get(SubmissionService::class)->submitSolution(
            $teamEntity, null, $problemEntity, $contest, 'c',
            [new UploadedFile(__FILE__, 'foo.c', null, null, true)],
            SubmissionSource::UNKNOWN, null, null, null, null, null, $message
        );
    }

    /**
     * Register, submit and take the resulting batch of judge tasks.
     *
     * @return array<int, array<string, mixed>> the claimed judge tasks
     */
    private function claimWorkForOneSubmission(string $problem = 'hello'): array
    {
        $this->registerJudgehost();
        $this->addSubmission(problem: $problem);

        $tasks = $this->fetchWork();
        self::assertNotEmpty($tasks, 'expected fetch-work to hand out judge tasks');
        // A real judge task carries type "judging_run"; "try_again" is the marker fetch-work
        // returns when it lost a race for the queue task.
        self::assertNotSame('try_again', $tasks[0]['type'] ?? null, 'fetch-work handed out no real work');

        return $tasks;
    }

    /**
     */
    private function reportRun(
        int $judgeTaskId,
        string $runResult,
        array $extra = [],
        int $expectedStatus = 200
    ): mixed {
        return $this->request(
            'POST',
            sprintf('/judgehosts/add-judging-run/%s/%d', self::HOSTNAME, $judgeTaskId),
            [
                'runresult' => $runResult,
                'runtime' => '0.01',
                'output_run' => base64_encode('run'),
                'output_diff' => base64_encode('diff'),
                'output_error' => base64_encode(''),
                'output_system' => base64_encode(''),
                'metadata' => base64_encode(''),
                // Mandatory, and a real judgedaemon always sends them.
                'start_time' => (string)(microtime(true) - 1),
                'end_time' => (string)microtime(true),
            ] + $extra,
            $expectedStatus
        );
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function updateJudging(int $judgeTaskId, array $parameters, string $hostname = self::HOSTNAME): void
    {
        // updateJudgingAction returns void, so Symfony answers 204 No Content.
        $this->request(
            'PUT',
            sprintf('/judgehosts/update-judging/%s/%d', $hostname, $judgeTaskId),
            $parameters,
            204
        );
    }

    private function judgingForTask(int $judgeTaskId): Judging
    {
        $run = $this->freshEm()->getRepository(JudgingRun::class)->findOneBy(['judgetaskid' => $judgeTaskId]);
        self::assertNotNull($run, "no judging run for judgetask $judgeTaskId");

        return $run->getJudging();
    }

    public function testRegisterCreatesTheJudgehost(): void
    {
        self::assertNull($this->em()->getRepository(Judgehost::class)->findOneBy(['hostname' => self::HOSTNAME]));

        $unfinished = $this->registerJudgehost();
        self::assertSame([], $unfinished, 'a fresh judgehost has no unfinished judgings to hand back');

        $judgehost = $this->freshEm()->getRepository(Judgehost::class)->findOneBy(['hostname' => self::HOSTNAME]);
        self::assertNotNull($judgehost);
        self::assertFalse($judgehost->getHidden());
    }

    /**
     * A judgedaemon registers again when it restarts. Anything it had claimed for a
     * still-pending judging (result IS NULL) is handed back so it can be judged again.
     */
    public function testRegisterGivesBackPendingWork(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];
        $judging = $this->judgingForTask($judgeTaskId);
        self::assertNull($judging->getResult());

        $unfinished = $this->registerJudgehost();
        self::assertSame([
            [
                'jobid' => $judging->getJudgingid(),
                'submitid' => $judging->getSubmission()->getExternalid(),
            ],
        ], $unfinished, 'a pending judging with claimed runs must be handed back on registration');

        $em = $this->freshEm();
        $judgeTask = $em->getRepository(JudgeTask::class)->find($judgeTaskId);
        self::assertNull($judgeTask->getJudgehost(), 'the claim must be released');
        self::assertNull($judgeTask->getStarttime(), 'the start time must be cleared with it');
    }

    /**
     * Remaining runs in a batch after lazy evaluation already decided a non-compiler-error
     * verdict are also released on registration.
     */
    public function testRegisterGivesBackUnfinishedWorkAfterLazyVerdict(): void
    {
        $this->registerJudgehost();
        $this->addSubmission(problem: 'boolfind');

        $tasks = $this->fetchWork();
        self::assertGreaterThan(1, count($tasks), 'expected a batch of judge tasks');

        $this->reportRun((int)$tasks[0]['judgetaskid'], 'wrong-answer');
        $judgeTaskId = (int)$tasks[1]['judgetaskid'];

        $unfinished = $this->registerJudgehost();
        self::assertNotEmpty($unfinished, 'the judgehost had unfinished work to hand back');

        $em = $this->freshEm();
        $judgeTask = $em->getRepository(JudgeTask::class)->find($judgeTaskId);
        self::assertNull($judgeTask->getJudgehost(), 'the claim must be released');
        self::assertNull($judgeTask->getStarttime(), 'the start time must be cleared with it');
    }

    public function testRegisterDoesNotGiveBackCompilerErrorJudging(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];

        $this->updateJudging($judgeTaskId, [
            'compile_success' => 0,
            'output_compile' => base64_encode('syntax error'),
            'compile_metadata' => base64_encode('meta'),
        ]);

        $unfinished = $this->registerJudgehost();
        self::assertSame([], $unfinished, 'a compiler-error judging must keep its judgehost association');

        $judgeTask = $this->freshEm()->getRepository(JudgeTask::class)->find($judgeTaskId);
        self::assertNotNull($judgeTask->getJudgehost(), 'the judgehost that compiled must be preserved');
    }

    public function testFetchWorkClaimsTheTasksAndStartsTheJudging(): void
    {
        $tasks = $this->claimWorkForOneSubmission();

        $em = $this->freshEm();
        $judgehost = $em->getRepository(Judgehost::class)->findOneBy(['hostname' => self::HOSTNAME]);

        foreach ($tasks as $task) {
            $judgeTask = $em->getRepository(JudgeTask::class)->find($task['judgetaskid']);
            self::assertNotNull($judgeTask);
            self::assertSame(
                $judgehost->getJudgehostid(),
                $judgeTask->getJudgehost()?->getJudgehostid(),
                'a handed-out judge task must be claimed by the requesting judgehost'
            );
            self::assertNotNull($judgeTask->getStarttime(), 'a handed-out judge task must have a start time');
        }

        $judging = $this->judgingForTask((int)$tasks[0]['judgetaskid']);
        self::assertNotNull($judging->getStarttime(), 'handing out work must start the judging');

        $queueTask = $em->getRepository(QueueTask::class)->findOneBy(['judging' => $judging->getJudgingid()]);
        if ($queueTask !== null) {
            self::assertNotNull($queueTask->getStartTime(), 'the queue task must be marked as being worked on');
        }
    }

    public function testFetchWorkDoesNotHandTheSameTaskToTwoJudgehosts(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $claimed = array_column($tasks, 'judgetaskid');

        $this->registerJudgehost('second-judgehost');
        $alsoClaimed = array_column($this->fetchWork('second-judgehost'), 'judgetaskid');

        self::assertSame(
            [],
            array_intersect($claimed, $alsoClaimed),
            'a judge task must never be handed to two judgehosts at once'
        );
    }

    public function testUpdateJudgingStoresCompileOutput(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];

        $this->updateJudging($judgeTaskId, [
            'compile_success' => 1,
            'output_compile' => base64_encode('compiling went fine'),
            'compile_metadata' => base64_encode('meta'),
        ]);

        $judging = $this->judgingForTask($judgeTaskId);
        self::assertSame('compiling went fine', $judging->getOutputCompile(true));
        self::assertNull($judging->getResult(), 'a successful compile must not decide the verdict');
    }

    public function testUpdateJudgingUpdatesJudgehostPolltime(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];

        $this->em()->getConnection()->executeStatement(
            'UPDATE judgehost SET polltime = 1.0 WHERE hostname = :hostname',
            ['hostname' => self::HOSTNAME]
        );

        $this->updateJudging($judgeTaskId, [
            'compile_success' => 1,
            'output_compile' => base64_encode('compiling went fine'),
            'compile_metadata' => base64_encode('meta'),
        ]);

        $judgehost = $this->freshEm()->getRepository(Judgehost::class)->findOneBy(['hostname' => self::HOSTNAME]);
        self::assertGreaterThan(1.0, (float)$judgehost->getPolltime());
    }

    public function testUpdateJudgingWithCompileErrorSetsTheVerdict(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];

        $this->updateJudging($judgeTaskId, [
            'compile_success' => 0,
            'output_compile' => base64_encode('syntax error'),
            'compile_metadata' => base64_encode('meta'),
        ]);

        $judging = $this->judgingForTask($judgeTaskId);
        self::assertSame(Judging::RESULT_COMPILER_ERROR, $judging->getResult());
        self::assertNotNull($judging->getEndtime(), 'a compile error finishes the judging');
        self::assertSame('syntax error', $judging->getOutputCompile(true));

        $remaining = $this->freshEm()->getRepository(JudgeTask::class)->findBy([
            'jobid' => $judging->getJudgingid(),
            'valid' => true,
        ]);
        self::assertSame([], $remaining, 'a compile error must invalidate the remaining judge tasks');
    }

    /**
     * When one judgehost compiles successfully and another fails compilation on the same
     * judging, the broken judgehost is disabled, an internal error is linked to the judging,
     * its unfinished tasks are returned and re-queued (even if the QueueTask had already been
     * deleted), and the healthy judgehost can fetch and finish the judging.
     */
    public function testCompileContradictionAfterSuccessDisablesBrokenJudgehostAndRequeuesTasks(): void
    {
        $brokenHost = 'broken-judgehost';
        $this->registerJudgehost(self::HOSTNAME);
        $this->registerJudgehost($brokenHost);
        $this->addSubmission(problem: 'boolfind');

        $healthyTasks = $this->fetchWork(self::HOSTNAME, 1);
        self::assertCount(1, $healthyTasks);
        $brokenTasks = $this->fetchWork($brokenHost, 100);
        self::assertNotEmpty($brokenTasks);

        $healthyTaskId = (int)$healthyTasks[0]['judgetaskid'];
        $brokenTaskId = (int)$brokenTasks[0]['judgetaskid'];
        $judgingId = $this->judgingForTask($healthyTaskId)->getJudgingid();

        // All tasks are now claimed, so another fetch-work deletes the QueueTask.
        self::assertSame([], $this->fetchWork(self::HOSTNAME));
        self::assertNull(
            $this->freshEm()->getRepository(QueueTask::class)->findOneBy(['judging' => $judgingId]),
            'QueueTask is deleted once all tasks are handed out'
        );

        // Healthy judgehost compiles successfully and finishes its run.
        $this->updateJudging($healthyTaskId, [
            'compile_success' => 1,
            'output_compile' => base64_encode('compiled ok'),
            'compile_metadata' => base64_encode('meta'),
        ]);
        $this->reportRun($healthyTaskId, 'correct');

        // Broken judgehost fails compilation on the same judging.
        $this->updateJudging($brokenTaskId, [
            'compile_success' => 0,
            'output_compile' => base64_encode('g++ not found'),
            'compile_metadata' => base64_encode('meta'),
        ], $brokenHost);

        $em = $this->freshEm();
        $judging = $em->getRepository(Judging::class)->find($judgingId);
        self::assertNull($judging->getResult(), 'contradicting compile error must not overwrite a pending judging');
        self::assertSame(0, $this->judgedCount($judgingId), 'a contradicting compile error must not log the judging as judged');
        self::assertNotNull($judging->getInternalError(), 'the judging must be linked to the internal error');
        self::assertSame(
            ['kind' => 'judgehost', 'hostname' => $brokenHost],
            $judging->getInternalError()->getDisabled()
        );

        self::assertFalse($em->getRepository(Judgehost::class)->findOneBy(['hostname' => $brokenHost])->getEnabled());
        self::assertTrue($em->getRepository(Judgehost::class)->findOneBy(['hostname' => self::HOSTNAME])->getEnabled());

        // The broken judgehost's tasks must be re-queued so the healthy judgehost can finish the judging.
        $requeuedTasks = $this->fetchWork(self::HOSTNAME);
        self::assertCount(count($brokenTasks), $requeuedTasks, 'healthy judgehost must receive the given-back tasks');
        foreach ($requeuedTasks as $task) {
            $this->reportRun((int)$task['judgetaskid'], 'correct');
        }

        $judging = $this->freshEm()->getRepository(Judging::class)->find($judgingId);
        self::assertSame(Judging::RESULT_CORRECT, $judging->getResult());
        self::assertNotNull($judging->getEndtime());
    }

    /**
     * When a broken judgehost fails compilation first and a healthy judgehost subsequently
     * compiles successfully on the same judging, the broken judgehost is disabled, an internal
     * error is linked to the judging, no invalid tasks are re-queued, and any run subsequently
     * reported by the healthy judgehost does not overwrite the compiler-error verdict or fail.
     */
    public function testCompileContradictionAfterErrorDisablesBrokenJudgehostAndHandlesRuns(): void
    {
        $brokenHost = 'broken-judgehost';
        $this->registerJudgehost($brokenHost);
        $this->registerJudgehost(self::HOSTNAME);
        $this->addSubmission(problem: 'boolfind');

        $brokenTasks = $this->fetchWork($brokenHost, 1);
        self::assertCount(1, $brokenTasks);
        $healthyTasks = $this->fetchWork(self::HOSTNAME, 100);
        self::assertNotEmpty($healthyTasks);

        $brokenTaskId = (int)$brokenTasks[0]['judgetaskid'];
        $healthyTaskId = (int)$healthyTasks[0]['judgetaskid'];
        $judgingId = $this->judgingForTask($brokenTaskId)->getJudgingid();

        // Broken judgehost reports compile error first.
        $this->updateJudging($brokenTaskId, [
            'compile_success' => 0,
            'output_compile' => base64_encode('g++ not found'),
            'compile_metadata' => base64_encode('meta'),
        ], $brokenHost);

        // Healthy judgehost reports compile success.
        $this->updateJudging($healthyTaskId, [
            'compile_success' => 1,
            'output_compile' => base64_encode('compiled ok'),
            'compile_metadata' => base64_encode('meta'),
        ]);

        $em = $this->freshEm();
        $judging = $em->getRepository(Judging::class)->find($judgingId);
        self::assertSame(Judging::RESULT_COMPILER_ERROR, $judging->getResult());
        self::assertNotNull($judging->getInternalError(), 'the judging must be linked to the internal error');
        self::assertSame(
            ['kind' => 'judgehost', 'hostname' => $brokenHost],
            $judging->getInternalError()->getDisabled()
        );
        self::assertFalse($em->getRepository(Judgehost::class)->findOneBy(['hostname' => $brokenHost])->getEnabled());
        self::assertTrue($em->getRepository(Judgehost::class)->findOneBy(['hostname' => self::HOSTNAME])->getEnabled());
        self::assertSame([], $this->fetchWork(self::HOSTNAME), 'invalid tasks must not be re-queued');

        // Reporting a run from the healthy judgehost must return 0 (no more work) and keep compiler-error.
        $needsMoreWork = $this->reportRun($healthyTaskId, 'wrong-answer');
        self::assertSame(0, $needsMoreWork);
        self::assertSame(
            Judging::RESULT_COMPILER_ERROR,
            $this->freshEm()->getRepository(Judging::class)->find($judgingId)->getResult()
        );
    }

    public function testDuplicateCompileErrorLogsJudgingOnlyOnce(): void
    {
        $secondHost = 'second-judgehost';
        $this->registerJudgehost(self::HOSTNAME);
        $this->registerJudgehost($secondHost);
        $this->addSubmission(problem: 'boolfind');

        $firstTasks = $this->fetchWork(self::HOSTNAME, 1);
        $secondTasks = $this->fetchWork($secondHost, 100);
        self::assertNotEmpty($firstTasks);
        self::assertNotEmpty($secondTasks);

        $firstTaskId = (int)$firstTasks[0]['judgetaskid'];
        $secondTaskId = (int)$secondTasks[0]['judgetaskid'];
        $judgingId = $this->judgingForTask($firstTaskId)->getJudgingid();

        $this->updateJudging($firstTaskId, [
            'compile_success' => 0,
            'output_compile' => base64_encode('syntax error'),
            'compile_metadata' => base64_encode('meta'),
        ]);
        $this->updateJudging($secondTaskId, [
            'compile_success' => 0,
            'output_compile' => base64_encode('syntax error'),
            'compile_metadata' => base64_encode('meta'),
        ], $secondHost);

        $em = $this->freshEm();
        self::assertSame(1, $this->judgedCount($judgingId), 'only the first judgehost to claim the compile error logs it');
        self::assertNull($em->getRepository(Judging::class)->find($judgingId)->getInternalError());
        self::assertTrue($em->getRepository(Judgehost::class)->findOneBy(['hostname' => self::HOSTNAME])->getEnabled());
        self::assertTrue($em->getRepository(Judgehost::class)->findOneBy(['hostname' => $secondHost])->getEnabled());
    }

    public function testJudgingIsCompletedOnceEveryRunIsReported(): void
    {
        $tasks = $this->claimWorkForOneSubmission();

        foreach ($tasks as $task) {
            $this->reportRun((int)$task['judgetaskid'], 'correct');
        }

        $judging = $this->judgingForTask((int)$tasks[0]['judgetaskid']);
        self::assertSame(Judging::RESULT_CORRECT, $judging->getResult());
        self::assertNotNull($judging->getEndtime());
    }

    public function testRunStoresTheDetailsOfEveryPass(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];

        $passes = [
            [
                'pass' => 1,
                'runresult' => 'correct',
                'runtime' => '0.01',
                'start_time' => '1000.5',
                'end_time' => '1001.5',
                'output_run' => base64_encode('run 1'),
                'output_diff' => base64_encode('diff 1'),
                'metadata' => base64_encode('meta 1'),
            ],
            [
                'pass' => 2,
                'runresult' => 'wrong-answer',
                'runtime' => '0.02',
                'start_time' => '1002.5',
                'end_time' => '1003.5',
                'input' => base64_encode('input 2'),
                'output_run' => base64_encode('run 2'),
                'compare_metadata' => base64_encode('validator 2'),
            ],
        ];
        $this->reportRun($judgeTaskId, 'wrong-answer', ['pass' => '2', 'passes' => json_encode($passes)]);
        // The judgedaemon retries a report it got no answer to, which must not add the passes again.
        $this->reportRun($judgeTaskId, 'wrong-answer', ['pass' => '2', 'passes' => json_encode($passes)]);

        $run = $this->freshEm()->getRepository(JudgingRun::class)->findOneBy(['judgetaskid' => $judgeTaskId]);
        self::assertSame(2, $run->getPass());
        self::assertSame('wrong-answer', $run->getRunresult());

        $stored = $run->getPasses()->toArray();
        self::assertCount(2, $stored);
        self::assertContainsOnlyInstancesOf(JudgingRunPass::class, $stored);
        self::assertSame([1, 2], array_map(static fn(JudgingRunPass $p) => $p->getPass(), $stored));
        self::assertSame('correct', $stored[0]->getRunresult());
        self::assertSame('run 1', $stored[0]->getOutput()->getOutputRun());
        self::assertSame('meta 1', $stored[0]->getOutput()->getMetadata());
        self::assertNull($stored[0]->getOutput()->getInput());
        self::assertSame('wrong-answer', $stored[1]->getRunresult());
        self::assertSame('input 2', $stored[1]->getOutput()->getInput());
        self::assertSame('validator 2', $stored[1]->getOutput()->getValidatorMetadata());
    }

    public function testRunWithoutPassesStoresNone(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];
        $this->reportRun($judgeTaskId, 'correct');

        $run = $this->freshEm()->getRepository(JudgingRun::class)->findOneBy(['judgetaskid' => $judgeTaskId]);
        self::assertCount(0, $run->getPasses());
    }

    public function testRunRejectsMalformedPasses(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];

        $this->reportRun($judgeTaskId, 'correct', ['passes' => json_encode(['pass' => 1])], 400);
        $this->reportRun($judgeTaskId, 'correct', ['passes' => json_encode([['runresult' => 'correct']])], 400);
        $this->reportRun($judgeTaskId, 'correct', ['passes' => json_encode([['pass' => 1], ['pass' => 1]])], 400);
    }

    /**
     * How often a judging was logged as judged. This happens once, by the judgehost that
     * records the verdict.
     */
    private function judgedCount(int $judgingId): int
    {
        return (int)$this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM auditlog WHERE datatype = :type AND dataid = :id AND action = :action',
            ['type' => 'judging', 'id' => (string)$judgingId, 'action' => 'judged']
        );
    }

    /**
     * Claim work and report every run but the last, returning what is needed to report the
     * last one. The test problem may have a single test case, so that the last run is the
     * only one.
     *
     * @return array{int, int} judging id, judge task id of the run still to report
     */
    private function claimAndReportAllButTheLastRun(): array
    {
        $tasks = $this->claimWorkForOneSubmission();
        $lastTaskId = (int)array_pop($tasks)['judgetaskid'];
        foreach ($tasks as $task) {
            $this->reportRun((int)$task['judgetaskid'], 'correct');
        }

        return [$this->judgingForTask($lastTaskId)->getJudgingid(), $lastTaskId];
    }

    public function testTheJudgehostThatCompletesAJudgingLogsItAsJudged(): void
    {
        [$judgingId, $lastTaskId] = $this->claimAndReportAllButTheLastRun();
        $before = $this->judgedCount($judgingId);

        $this->reportRun($lastTaskId, 'correct');

        self::assertSame($before + 1, $this->judgedCount($judgingId));
    }

    /**
     * Two judgehosts report the last runs of a judging at the same time: both see it complete
     * and compute the same verdict. Playing the other judgehost, record the verdict just
     * before this one claims it. The loser must not act on the change from "no result".
     */
    public function testALostVerdictClaimDoesNotLogTheJudgingAgain(): void
    {
        [$judgingId, $lastTaskId] = $this->claimAndReportAllButTheLastRun();
        $before = $this->judgedCount($judgingId);

        $conn = $this->em()->getConnection();
        StatementHookMiddleware::once(
            'UPDATE judging SET result = ',
            static function () use ($conn, $judgingId): void {
                $conn->executeStatement(
                    'UPDATE judging SET result = :result WHERE judgingid = :id AND result IS NULL',
                    ['result' => Judging::RESULT_CORRECT, 'id' => $judgingId]
                );
            }
        );

        $this->reportRun($lastTaskId, 'correct');

        self::assertSame($before, $this->judgedCount($judgingId), 'only the winner acts on the verdict');
        self::assertSame(Judging::RESULT_CORRECT, $this->freshEm()->getRepository(Judging::class)->find($judgingId)->getResult());
    }

    /**
     * As above, for the end time: the other judgehost sets it between this one seeing it unset
     * and writing it. The end time it set must stand.
     */
    public function testALostEndtimeClaimKeepsTheOtherEndtime(): void
    {
        [$judgingId, $lastTaskId] = $this->claimAndReportAllButTheLastRun();

        $otherEndtime = '1000000000.000000000';
        $conn = $this->em()->getConnection();
        StatementHookMiddleware::once(
            'UPDATE judging SET endtime = ',
            static function () use ($conn, $judgingId, $otherEndtime): void {
                $conn->executeStatement(
                    'UPDATE judging SET endtime = :endtime WHERE judgingid = :id AND endtime IS NULL',
                    ['endtime' => $otherEndtime, 'id' => $judgingId]
                );
            }
        );

        $this->reportRun($lastTaskId, 'correct');

        $judging = $this->freshEm()->getRepository(Judging::class)->find($judgingId);
        self::assertEquals((float)$otherEndtime, (float)$judging->getEndtime());
        self::assertSame(Judging::RESULT_CORRECT, $judging->getResult());
    }

    /**
     * An auto-applying rejudging is applied by the judgehost that reports its last run: the
     * new judging becomes the valid one, the submission is released from the rejudging and
     * the rejudging is finished. This is the only path that reaches the auto-apply branch of
     * maybeUpdateActiveJudging().
     */
    public function testCompletingAnAutoApplyRejudgingAppliesIt(): void
    {
        [$originalJudgingId, $submissionId, $rejudgingId] = $this->rejudgeOneCorrectSubmission();

        // Judge the submission again; the last run applies the rejudging.
        $rejudgeTasks = $this->fetchWork();
        self::assertNotEmpty($rejudgeTasks, 'the rejudging must produce new work');
        self::assertNotSame('try_again', $rejudgeTasks[0]['type'] ?? null);
        foreach ($rejudgeTasks as $task) {
            $this->reportRun((int)$task['judgetaskid'], 'correct');
        }

        $em = $this->freshEm();

        $newJudging = $this->judgingForTask((int)$rejudgeTasks[0]['judgetaskid']);
        self::assertSame($rejudgingId, $newJudging->getRejudging()?->getRejudgingid());
        self::assertTrue($newJudging->getValid(), 'the rejudged judging must become the valid one');
        self::assertSame(Judging::RESULT_CORRECT, $newJudging->getResult(), 'the rejudged judging must record its verdict');
        self::assertNotNull($newJudging->getEndtime(), 'the rejudged judging must be ended');

        $superseded = $em->getRepository(Judging::class)->find($originalJudgingId);
        self::assertFalse($superseded->getValid(), 'the original judging must be superseded');

        $submission = $em->getRepository(Submission::class)->find($submissionId);
        self::assertNull($submission->getRejudging(), 'applying releases the submission');

        $rejudging = $em->getRepository(Rejudging::class)->find($rejudgingId);
        self::assertNotNull($rejudging->getEndtime(), 'the rejudging must be finished');
    }

    public function testIntermediateRunDoesNotApplyRejudging(): void
    {
        [$originalJudgingId, , $rejudgingId] = $this->rejudgeOneCorrectSubmission('boolfind');

        $rejudgeTasks = $this->fetchWork();
        self::assertGreaterThan(1, count($rejudgeTasks));

        $firstTaskId = (int)$rejudgeTasks[0]['judgetaskid'];
        $this->reportRun($firstTaskId, 'correct');

        $em = $this->freshEm();
        self::assertFalse($this->judgingForTask($firstTaskId)->getValid());
        self::assertTrue($em->getRepository(Judging::class)->find($originalJudgingId)->getValid());
        self::assertNull($em->getRepository(Rejudging::class)->find($rejudgingId)->getEndtime());
    }

    /**
     * Judge a submission, then start an auto-applying rejudging of it.
     *
     * @return array{int, int, int} original judging id, submission id, rejudging id
     */
    private function rejudgeOneCorrectSubmission(string $problem = 'hello'): array
    {
        $originalTasks = $this->claimWorkForOneSubmission($problem);
        foreach ($originalTasks as $task) {
            $this->reportRun((int)$task['judgetaskid'], 'correct');
        }

        // Read the ids without hydrating entities: clearing the entity manager here would
        // detach the security token's user, which createRejudging() records as the rejudging's
        // start user and would then reject as an unknown entity.
        $em = $this->em();
        $originalJudgingId = (int)$em->getConnection()->fetchOne(
            'SELECT judgingid FROM judging_run WHERE judgetaskid = ?',
            [(int)$originalTasks[0]['judgetaskid']]
        );
        $submissionId = (int)$em->getConnection()->fetchOne(
            'SELECT submitid FROM judging WHERE judgingid = ?',
            [$originalJudgingId]
        );

        $originalJudging = $em->getRepository(Judging::class)->find($originalJudgingId);
        $em->refresh($originalJudging);

        // The security token still holds the judgehost user from the API calls above, which
        // belongs to the container of a since-rebooted kernel. createRejudging() stores it as
        // the rejudging's start user, and this entity manager would reject it as unknown.
        // A rejudging without a start user is valid, so just drop the token.
        self::getContainer()->get('security.token_storage')->setToken(null);

        $skipped = [];
        $rejudging = self::getContainer()->get(RejudgingService::class)->createRejudging(
            'testing auto apply',
            JudgeTask::PRIORITY_DEFAULT,
            [$originalJudging],
            true,
            null,
            0,
            null,
            $skipped
        );
        self::assertNotNull($rejudging, 'the rejudging should have been created');

        return [$originalJudgingId, $submissionId, $rejudging->getRejudgingid()];
    }

    /**
     * A compile error reported for a rejudged submission goes through
     * updateJudgingAction's claim and then applies the rejudging, which is the only path that
     * reaches both the guarded claim and the locked transaction behind it.
     */
    public function testCompileErrorOnARejudgingAppliesIt(): void
    {
        [$originalJudgingId, $submissionId, $rejudgingId] = $this->rejudgeOneCorrectSubmission();

        $rejudgeTasks = $this->fetchWork();
        self::assertNotEmpty($rejudgeTasks, 'the rejudging must produce new work');
        self::assertNotSame('try_again', $rejudgeTasks[0]['type'] ?? null);

        $this->updateJudging((int)$rejudgeTasks[0]['judgetaskid'], [
            'compile_success' => 0,
            'output_compile' => base64_encode('syntax error'),
            'compile_metadata' => base64_encode('meta'),
        ]);

        $em = $this->freshEm();

        $newJudging = $this->judgingForTask((int)$rejudgeTasks[0]['judgetaskid']);
        self::assertSame(Judging::RESULT_COMPILER_ERROR, $newJudging->getResult());
        self::assertSame('syntax error', $newJudging->getOutputCompile(true));
        self::assertTrue($newJudging->getValid(), 'the rejudged judging must become the valid one');

        $superseded = $em->getRepository(Judging::class)->find($originalJudgingId);
        self::assertFalse($superseded->getValid(), 'the original judging must be superseded');

        $submission = $em->getRepository(Submission::class)->find($submissionId);
        self::assertNull($submission->getRejudging(), 'applying releases the submission');

        $rejudging = $em->getRepository(Rejudging::class)->find($rejudgingId);
        self::assertNotNull($rejudging->getEndtime(), 'the rejudging must be finished');
    }

    public function testInternalErrorDisablesTheJudgehostAndGivesBackWork(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];
        $judging = $this->judgingForTask($judgeTaskId);

        $this->request('POST', '/judgehosts/internal-error', [
            'description' => 'runguard crashed',
            'judgehostlog' => base64_encode('a log'),
            'disabled' => json_encode(['kind' => 'judgehost', 'hostname' => self::HOSTNAME]),
            'judgetaskid' => $judgeTaskId,
            'hostname' => self::HOSTNAME,
            'cid' => $judging->getContest()->getCid(),
        ]);

        $em = $this->freshEm();
        $error = $em->getRepository(InternalError::class)->findOneBy(['description' => 'runguard crashed']);
        self::assertNotNull($error, 'an internal error must be recorded');
        self::assertSame('open', $error->getStatus());

        $judgehost = $em->getRepository(Judgehost::class)->findOneBy(['hostname' => self::HOSTNAME]);
        self::assertFalse($judgehost->getEnabled(), 'reporting a judgehost-kind internal error disables it');

        // The unfinished work must be released so another judgehost can pick it up.
        $stillOurs = $em->getRepository(JudgeTask::class)->findBy([
            'jobid' => $judging->getJudgingid(),
            'judgehost' => $judgehost,
            'valid' => true,
        ]);
        self::assertSame([], $stillOurs, 'unfinished judge tasks must be given back');
    }

    /**
     * An internal error blamed on a compile script takes every unclaimed judge task that uses
     * that script out of the queue and flags their judgings.
     */
    public function testInternalErrorForACompileScriptInvalidatesQueuedJudgeTasks(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];
        $compileScriptId = $tasks[0]['compile_script_id'];

        // A second submission in the same language gives us a judge task that uses the same
        // compile script and is still unclaimed, which is what this branch acts on.
        $queued = $this->addSubmission();
        $queuedJudgingId = $queued->getJudgings()->first()->getJudgingid();

        $this->request('POST', '/judgehosts/internal-error', [
            'description' => 'compile script is broken',
            'judgehostlog' => base64_encode('a log'),
            'disabled' => json_encode([
                'kind' => 'compile_script',
                'compile_script_id' => $compileScriptId,
            ]),
            'judgetaskid' => $judgeTaskId,
            'hostname' => self::HOSTNAME,
        ]);

        $em = $this->freshEm();

        $error = $em->getRepository(InternalError::class)
            ->findOneBy(['description' => 'compile script is broken']);
        self::assertNotNull($error, 'an internal error must be recorded');
        // The immutable executable is remapped to its mutable counterpart before recording.
        self::assertSame('executable', $error->getDisabled()['kind']);

        $stillQueued = $em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM judgetask'
            . ' WHERE compile_script_id = :id AND judgehostid IS NULL AND valid = 1',
            ['id' => $compileScriptId]
        );
        self::assertSame(0, (int)$stillQueued, 'unclaimed judge tasks for a broken script must be invalidated');

        $queuedJudging = $em->getRepository(Judging::class)->find($queuedJudgingId);
        self::assertNotNull(
            $queuedJudging->getInternalError(),
            'the judging of an invalidated judge task must be linked to the internal error'
        );
    }

    public function testCheckVersionsRecordsTheReportedVersion(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];

        $this->request('PUT', sprintf('/judgehosts/check_versions/%d', $judgeTaskId), [
            'hostname' => self::HOSTNAME,
            'compiler' => base64_encode('gcc 14.1.0'),
            'runner' => base64_encode('gcc 14.1.0'),
        ]);

        $em = $this->freshEm();
        $judgeTask = $em->getRepository(JudgeTask::class)->find($judgeTaskId);
        $version = $judgeTask->getVersion();

        self::assertNotNull($version, 'the judge task must be linked to the reported version');
        self::assertTrue($version->getActive());
        self::assertSame('gcc 14.1.0', $version->getCompilerVersion());
        self::assertSame('gcc 14.1.0', $version->getRunnerVersion());

        // Trust On First Use: the first reported versions become the language's canonical ones.
        $language = $version->getLanguage();
        self::assertSame('gcc 14.1.0', $language->getCompilerVersion());
        self::assertSame('gcc 14.1.0', $language->getRunnerVersion());
    }

    public function testCheckVersionsSupersedesAPreviousVersion(): void
    {
        $tasks = $this->claimWorkForOneSubmission();
        $judgeTaskId = (int)$tasks[0]['judgetaskid'];
        $url = sprintf('/judgehosts/check_versions/%d', $judgeTaskId);

        $this->request('PUT', $url, [
            'hostname' => self::HOSTNAME,
            'compiler' => base64_encode('gcc 13.0.0'),
        ]);
        $this->request('PUT', $url, [
            'hostname' => self::HOSTNAME,
            'compiler' => base64_encode('gcc 14.1.0'),
        ]);

        $em = $this->freshEm();
        $judgehost = $em->getRepository(Judgehost::class)->findOneBy(['hostname' => self::HOSTNAME]);
        $active = $em->getRepository(Version::class)->findBy(['judgehost' => $judgehost, 'active' => true]);

        self::assertCount(1, $active, 'exactly one version stays active per judgehost and language');
        self::assertSame('gcc 14.1.0', $active[0]->getCompilerVersion());
    }
}
