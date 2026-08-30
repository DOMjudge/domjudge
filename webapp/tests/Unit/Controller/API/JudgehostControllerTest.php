<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\API;

use App\DataFixtures\Test\ExtraJudgehostFixture;
use App\Entity\JudgingRun;
use App\Entity\Problem;
use App\Entity\Submission;
use Doctrine\ORM\EntityManagerInterface;
use Generator;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class JudgehostControllerTest extends BaseTestCase
{
    protected ?string $apiEndpoint = 'judgehosts';
    protected ?string $apiUser     = 'admin';

    protected static string $skipMessageCI  = "This is very dependent on the contributor setup, check this in CI.";
    protected static string $skipMessageIDs = "Filtering on IDs not implemented in this endpoint.";

    protected array $expectedObjects = [];

    protected array $expectedAbsent = ['4242', 'nonexistent'];

    public function testList(): void
    {
        if (getenv("CI")) {
            parent::testList();
        } else {
            static::markTestSkipped(static::$skipMessageCI);
        }
    }

    public function testListWithIds(): void
    {
        static::markTestSkipped(static::$skipMessageIDs);
    }

    public function testListWithIdsNotArray(): void
    {
        static::markTestSkipped(static::$skipMessageIDs);
    }

    public function testListWithAbsentIds(): void
    {
        static::markTestSkipped(static::$skipMessageIDs);
    }

    public function provideSingle(): Generator
    {
        foreach ($this->expectedObjects as $expectedProperties) {
            yield [$expectedProperties['hostname'], $expectedProperties];
        }
    }

    /**
     * Test that the endpoint returns an empty list for objects that don't exist.
     *
     * @dataProvider provideSingleNotFound
     */
    public function testSingleNotFound(string $id): void
    {
        $id = $this->resolveReference($id);
        $url = $this->helperGetEndpointURL($this->apiEndpoint, $id);
        $object = $this->verifyApiJsonResponse('GET', $url, 200, $this->apiUser);
        static::assertEquals([], $object);
    }

    /**
     * Test that an entry point is only stored when it is a valid filename, since it is detected
     * from the compile output, which is under control of the submitter.
     */
    public function testUpdateJudgingChecksEntryPoint(): void
    {
        $this->loadFixture(ExtraJudgehostFixture::class);

        // Adding a submission also creates the judgetasks and judging runs updated below.
        $contestId = $this->getDemoContestId();
        $problemId = $this->resolveEntityId(Problem::class, '1');
        $submitted = $this->verifyApiJsonResponse(
            'POST', "/contests/$contestId/submissions", 200, 'demo',
            ['problem' => $problemId, 'language' => 'cpp'],
            ['code' => new UploadedFile(__FILE__, 'somefile.cpp')]
        );
        static::assertIsArray($submitted);
        $submissionId = $submitted['id'];

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->find($submissionId);
        static::assertInstanceOf(Submission::class, $submission);
        $judgingRun = $em->getRepository(JudgingRun::class)
            ->findOneBy(['judging' => $submission->getJudgings()->first()]);
        static::assertInstanceOf(JudgingRun::class, $judgingRun);
        $judgeTaskId = $judgingRun->getJudgeTaskId();
        static::assertNotNull($judgeTaskId);

        $this->updateJudging($judgeTaskId, 'Main -u root');
        static::assertNull($this->getEntryPoint($submissionId));

        $this->updateJudging($judgeTaskId, 'Main');
        static::assertEquals('Main', $this->getEntryPoint($submissionId));
    }

    /**
     * Get the entry point stored for the given submission, reading it from the database again.
     */
    private function getEntryPoint(string|int $submissionId): ?string
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $submission = $em->getRepository(Submission::class)->find($submissionId);
        static::assertInstanceOf(Submission::class, $submission);

        return $submission->getEntryPoint();
    }

    /**
     * Report a successful compilation with the given entry point, as a judgehost would.
     */
    private function updateJudging(int $judgeTaskId, string $entryPoint): void
    {
        $adminPasswordFile = sprintf(
            '%s/%s',
            static::getContainer()->getParameter('domjudge.etcdir'),
            'initial_admin_password.secret'
        );
        // The admin has the judgehost role through the role hierarchy.
        $this->client->request(
            'PUT',
            sprintf('/api/judgehosts/update-judging/%s/%d', ExtraJudgehostFixture::HOSTNAME, $judgeTaskId),
            [
                'compile_success'  => 1,
                'output_compile'   => base64_encode('compiler output'),
                'compile_metadata' => base64_encode("entry_point: $entryPoint\n"),
                'entry_point'      => $entryPoint,
            ],
            [],
            [
                'PHP_AUTH_USER' => 'admin',
                'PHP_AUTH_PW'   => trim(file_get_contents($adminPasswordFile)),
            ]
        );
        static::assertTrue($this->client->getResponse()->isSuccessful(), var_export($this->client->getResponse(), true));
    }
}
