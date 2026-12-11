<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Jury;

use PHPUnit\Framework\Attributes\DataProvider;
use App\DataFixtures\Test\SampleSubmissionsFixture;
use App\Doctrine\DBAL\Types\JudgeTaskType;
use App\Entity\Contest;
use App\Entity\JudgeTask;
use App\Entity\Judging;
use App\Entity\Problem;
use App\Entity\Submission;
use App\Entity\SubmissionSource;
use App\Entity\Team;
use App\Entity\Version;
use App\Service\SubmissionService;
use App\Tests\Unit\BaseTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Generator;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class SubmissionControllerTest extends BaseTestCase
{
    protected array         $roles   = ['jury'];
    protected static string $baseURL = '/jury/contests/demo/submissions';

    /**
     * Test that the basic building blocks of the index page are there.
     */
    public function testIndexBasic(): void
    {
        $this->verifyPageResponse('GET', static::$baseURL, 200);
    }

    /**
     * Test the filtered views do throw server errors.
     */
    #[DataProvider('provideViews')]
    public function testIndexViewFilter(string $filter, array $fixtures): void
    {
        $this->loadFixtures($fixtures);
        $this->verifyPageResponse('GET', static::$baseURL . '?view=' . $filter, 200);
    }

    public static function provideViews(): Generator
    {
        foreach ([[], [SampleSubmissionsFixture::class]] as $fixtures) {
            foreach (['all', 'unjudged', 'unverified'] as $view) {
                yield [$view, $fixtures];
            }
        }
    }

    public function testFilterFormSameSite(): void
    {
        $this->submitResultFilter([]);
        self::assertSame(['correct'], json_decode($this->filterCookie() ?? 'null', true)['result'] ?? null);
    }

    public function testFilterFormRejectsCrossSite(): void
    {
        $this->submitResultFilter(['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertNull($this->filterCookie());
    }

    private function filterCookie(): ?string
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'domjudge_submissionsfilter') {
                return $cookie->getValue();
            }
        }
        return null;
    }

    /**
     * @param array<string, string> $server
     */
    private function submitResultFilter(array $server): void
    {
        $this->verifyPageResponse('GET', static::$baseURL, 200);
        $form = $this->getCurrentCrawler()->selectButton('Apply filters')->form();
        $this->client->submit($form, ['submissions_filter[result]' => ['correct']], $server);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function addSubmission(): Submission
    {
        $em = $this->em();

        $message = null;
        return self::getContainer()->get(SubmissionService::class)->submitSolution(
            $em->getRepository(Team::class)->findOneBy(['name' => 'DOMjudge']),
            null,
            $em->getRepository(Problem::class)->findOneBy(['externalid' => 'hello']),
            $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']),
            'c',
            [new UploadedFile(__FILE__, 'foo.c', null, null, true)],
            SubmissionSource::UNKNOWN, null, null, null, null, null, $message
        );
    }

    /**
     * verifyPageResponse() cannot send a request body, so post the form directly.
     *
     * @param array<string, string> $parameters
     */
    private function postVerify(int $judgingId, array $parameters): void
    {
        // Send the referer a browser would: the page holding the form. BrowserKit would
        // otherwise reuse the previous request's URI, a POST-only route.
        $this->client->request(
            'POST',
            sprintf('/jury/%d/verify', $judgingId),
            $parameters,
            [],
            ['HTTP_REFERER' => 'http://localhost' . static::$baseURL]
        );
        $response = $this->client->getResponse();
        self::assertEquals(302, $response->getStatusCode(), (string)$response->getContent());
    }

    /**
     * The request wrote through its own entity manager; start from a clean identity map.
     */
    private function reloadJudging(int $judgingId): Judging
    {
        $em = $this->em();
        $em->clear();

        return $em->getRepository(Judging::class)->find($judgingId);
    }

    /**
     * Marking a judging verified records the verdict as checked and remembers which jury
     * member checked it; unmarking clears the jury member again.
     */
    public function testVerifyAndUnverifyJudging(): void
    {
        $judgingId = $this->addSubmission()->getJudgings()->first()->getJudgingid();

        $this->postVerify($judgingId, ['verified' => '1', 'comment' => 'looks right']);

        $judging = $this->reloadJudging($judgingId);
        self::assertTrue($judging->getVerified());
        self::assertSame('demo', $judging->getJuryMember());
        self::assertSame('looks right', $judging->getVerifyComment());

        $this->postVerify($judgingId, ['verified' => '0']);

        $judging = $this->reloadJudging($judgingId);
        self::assertFalse($judging->getVerified());
        self::assertNull($judging->getJuryMember(), 'unverifying must release the claim');
    }

    /**
     * When verification is required, the verification is also logged to the event feed.
     */
    public function testVerifyingLogsAnEventWhenVerificationIsRequired(): void
    {
        $judgingId = $this->addSubmission()->getJudgings()->first()->getJudgingid();

        $this->withChangedConfiguration('verification_required', true, function () use ($judgingId): void {
            $count = fn(): int => (int)$this->em()->getConnection()->fetchOne(
                "SELECT COUNT(*) FROM event WHERE endpointtype = 'judgements' AND endpointid = ?",
                [(string)$judgingId]
            );
            $before = $count();

            $this->postVerify($judgingId, ['verified' => '1', 'comment' => 'looks right']);

            self::assertGreaterThan($before, $count(), 'verifying must log an event for the judging');
        });
    }

    public function testHighlightsCompilerVersionDifferencesOnJudging(): void
    {
        $em = $this->em();
        $submission = $this->addSubmission();
        /** @var Judging $judging1 */
        $judging1 = $submission->getJudgings()->first();
        /** @var JudgeTask $task1 */
        $task1 = $em->getRepository(JudgeTask::class)->findOneBy(['jobid' => $judging1->getJudgingid()]);

        $language = $submission->getLanguage()->setCompilerVersion('gcc 14.2.0');
        $version1 = (new Version())->setLanguage($language)->setCompilerVersion('gcc 14.2.0');
        $version2 = (new Version())->setLanguage($language)->setCompilerVersion('gcc 13.3.0');
        $judging1->setValid(false);
        $judging2 = (new Judging())
            ->setContest($submission->getContest())
            ->setSubmission($submission)
            ->setOriginalJudging($judging1)
            ->setValid(true);
        $task1->setVersion($version1);

        foreach ([$version1, $version2, $judging2] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $task2 = (new JudgeTask())
            ->setType(JudgeTaskType::JUDGING_RUN)
            ->setPriority(JudgeTask::PRIORITY_DEFAULT)
            ->setJobId($judging2->getJudgingid())
            ->setSubmission($submission)
            ->setVersion($version2)
            ->setTestcaseId($task1->getTestcaseId())
            ->setCompileConfig($task1->getCompileConfig())
            ->setRunConfig($task1->getRunConfig())
            ->setCompareConfig($task1->getCompareConfig());
        $em->persist($task2);
        $em->flush();

        $this->verifyPageResponse('GET', static::$baseURL . '/' . $submission->getExternalid(), 200);
        $text = $this->getCurrentCrawler()->text();
        self::assertStringContainsString('Compiler version changes:', $text);
        self::assertStringContainsString('gcc 13.3.0 → gcc 14.2.0', $text);
        self::assertStringContainsString(
            sprintf('used a different compiler version than the previous judging j%d:', $judging1->getJudgingid()),
            $text
        );
    }
}
