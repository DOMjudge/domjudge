<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Jury;

use App\DataFixtures\Test\AddProblemAttachmentFixture;
use App\DataFixtures\Test\PreviousSubmissionTestcaseRunsFixture;
use App\DataFixtures\Test\SampleSubmissionsInBucketsFixture;
use App\Entity\AuditLog;
use App\Entity\Contest;
use App\Entity\Problem;
use App\Entity\ProblemAttachment;
use App\Entity\ProblemStatementContent;
use App\Entity\ContestProblem;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ProblemControllerTest extends JuryControllerTestCase
{
    protected static string  $baseUrl                  = '/jury/problems';
    protected static array   $exampleEntries           = ['Hello World', 'default', 5, 'boolfind', 'fltcmp', 'hello'];
    protected static string  $shortTag                 = 'problem';
    protected static array   $deleteEntities           = ['Hello World','Float special compare test'];
    protected static string  $deleteEntityIdentifier   = 'name';
    protected static string  $getIDFunc                = 'getExternalid';
    protected static string  $className                = Problem::class;
    protected static array   $DOM_elements             = [
        'h1'                            => ['Problems in contest Demo contest'],
        'a.btn[title="Import problem"]' => ['admin' => [" Import problem"], 'jury' => []]
    ];
    protected static string  $identifyingEditAttribute = 'name';
    protected static ?string $defaultEditEntityName    = 'Hello World';
    // Note: we replace the deleteurl in testDeleteExtraEntity below with the actual attachment ID.
    // This can change when running the tests multiple times.
    protected static ?array $deleteExtra      = [
        'pageurl'   => '/jury/problems/boolfind',
        'deleteurl' => '/jury/problems/attachments/1/delete',
        'selector'  => 'interactor'
    ];
    protected static string $addForm          = 'problem[';
    protected static array  $addEntitiesShown = ['name'];
    protected static array  $addEntities      = [['name'                 => 'Problem',
                                                  'timelimit'            => '1',
                                                  'memlimit'             => '1073741824',
                                                  'outputlimit'          => '1073741824',
                                                  'problemstatementFile' => '',
                                                  'runExecutable'        => 'boolfind_cmp',
                                                  'compareExecutable'    => '',
                                                  'specialCompareArgs'   => ''],
                                                 ['name'                 => '🙃 Unicode in name'],
                                                 ['name'                 => 'Long time',
                                                  'timelimit'            => '3600'],
                                                 ['name'                 => 'Default limits',
                                                  'memlimit'             => '',
                                                  'outputlimit'          => ''],
                                                 ['name'                 => 'Args',
                                                  'specialCompareArgs'   => 'args'],
                                                 ['name'                 => 'Args with Unicode',
                                                  'specialCompareArgs'   => '🙃 #Should not happen'],
                                                 ['name'                 => 'Split Run/Compare'],
                                                 ['externalid'           => '._-3xternal1']];
    protected static array  $addEntitiesFailure = ['This value should not be blank.' => [['name' => '']],
                                                   'Only letters, numbers, dashes, underscores and dots are allowed.' => [['externalid' => 'limited_special_chars!']],
                                                   // This is a placeholder on the Add/Edit page
                                                   'leave empty for default' => [['memlimit' => 'zero'],
                                                                                 ['timelimit' => 'zero'],
                                                                                 ['outputlimit' => 'zero'],
                                                                                 ['memlimit' => '-1'],
                                                                                 ['timelimit' => '-1'],
                                                                                 ['outputlimit' => '-1']]];

    public static function helperProvideTranslateAddEntity(array $entity, array $expected): array
    {
        return [$entity, $expected];
    }

    /**
     * @return array{0: UploadedFile, 1: string}
     */
    private static function temporaryProblemStatementFile(string $content): array
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'problem-statement-');
        self::assertIsString($tempFile);
        self::assertNotFalse(file_put_contents($tempFile, $content));

        return [new UploadedFile($tempFile, 'problem.txt', 'text/plain', null, true), $tempFile];
    }

    private function submitProblemEditForm(
        string $problemId,
        ?UploadedFile $statement = null,
        bool $clearStatement = false
    ): void {
        $this->verifyPageResponse('GET', static::$baseUrl . "/$problemId/edit", 200);
        $form = $this->getCurrentCrawler()->selectButton('Save')->form();
        $formName = str_replace('[', '', static::$addForm);
        if ($clearStatement) {
            $form[$formName]['clearProblemstatement']->tick();
        }

        $rawValues = $form->getPhpValues();
        $rawFiles = $form->getPhpFiles();
        if ($statement !== null) {
            $rawFiles[$formName] ??= [];
            $rawFiles[$formName]['problemstatementFile'] = $statement;
        }

        $this->client->request($form->getMethod(), $form->getUri(), $rawValues, $rawFiles);
        self::assertTrue(
            $this->client->getResponse()->isRedirect(),
            $this->client->getResponse()->getContent() ?: ''
        );
    }

    public function testDeleteExtraEntity(): void
    {
        $this->loadFixture(AddProblemAttachmentFixture::class);
        $attachmentId = $this->resolveReference(AddProblemAttachmentFixture::class . ':attachment', ProblemAttachment::class);
        static::$deleteExtra['deleteurl'] = "/jury/problems/attachments/$attachmentId/delete";
        parent::testDeleteExtraEntity();
    }

    public function testProblemStatementUploadPreserveReplaceAndDelete(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $problemId = 'statement-regression';
        $problem = (new Problem())
            ->setExternalid($problemId)
            ->setName('Statement regression')
            ->setTimelimit(1);
        $em->persist($problem);
        $em->flush();
        $em->clear();

        $firstContent = "first problem statement\n";
        [$firstStatement, $firstPath] = self::temporaryProblemStatementFile($firstContent);
        try {
            $this->submitProblemEditForm($problemId, $firstStatement);
        } finally {
            @unlink($firstPath);
        }

        $em->clear();
        $problem = $em->getRepository(Problem::class)->findOneBy(['externalid' => $problemId]);
        self::assertInstanceOf(Problem::class, $problem);
        self::assertSame($firstContent, $problem->getProblemstatement());
        self::assertSame('txt', $problem->getProblemstatementType());
        self::assertCount(1, $em->getRepository(ProblemStatementContent::class)->findBy(['problem' => $problem]));

        // A normal edit without a new file must preserve the managed statement.
        $this->submitProblemEditForm($problemId);
        $em->clear();
        $problem = $em->getRepository(Problem::class)->findOneBy(['externalid' => $problemId]);
        self::assertInstanceOf(Problem::class, $problem);
        self::assertSame($firstContent, $problem->getProblemstatement());
        self::assertCount(1, $em->getRepository(ProblemStatementContent::class)->findBy(['problem' => $problem]));

        $secondContent = "replacement problem statement\n";
        [$secondStatement, $secondPath] = self::temporaryProblemStatementFile($secondContent);
        try {
            $this->submitProblemEditForm($problemId, $secondStatement);
        } finally {
            @unlink($secondPath);
        }

        $em->clear();
        $problem = $em->getRepository(Problem::class)->findOneBy(['externalid' => $problemId]);
        self::assertInstanceOf(Problem::class, $problem);
        self::assertSame($secondContent, $problem->getProblemstatement());
        self::assertSame('txt', $problem->getProblemstatementType());
        self::assertCount(1, $em->getRepository(ProblemStatementContent::class)->findBy(['problem' => $problem]));

        $this->submitProblemEditForm($problemId, clearStatement: true);
        $em->clear();
        $problem = $em->getRepository(Problem::class)->findOneBy(['externalid' => $problemId]);
        self::assertInstanceOf(Problem::class, $problem);
        self::assertNull($problem->getProblemStatementContent());
        self::assertNull($problem->getProblemstatementType());
        self::assertCount(0, $em->getRepository(ProblemStatementContent::class)->findBy(['problem' => $problem]));
    }

    public function testSamplesZip(): void
    {
        $this->logIn();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var Problem $problem */
        $problem = $em->getRepository(Problem::class)->findOneBy(['externalid' => 'hello']);
        $sample = $problem->getTestcases()->get(0);
        // The jury can also download samples of problems teams cannot submit to.
        $problem->getContestProblems()->first()->setAllowSubmit(false);
        $em->flush();

        $this->client->request('GET', '/jury/problems/hello/samples.zip');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $content = $this->unzipString($this->client->getInternalResponse()->getContent());
        self::assertSame(['1.in' => $sample->getContent()->getInput(), '1.ans' => $sample->getContent()->getOutput()], $content);

        // Without any samples there is nothing to download.
        $sample->setSample(false);
        $em->flush();

        $this->client->request('GET', '/jury/problems/hello/samples.zip');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testLockedContest(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $contest->setIsLocked(true);
        $contestId = $contest->getCid();
        $problem = $em->getRepository(Problem::class)->findOneBy(['probid' => 1]);
        $probId = $problem->getExternalid();
        $editUrl = "/jury/problems/$probId/edit";
        $deleteUrl = "/jury/problems/$probId/delete";
        $problemUrl = "/jury/problems/$probId";
        $em->flush();

        $this->verifyPageResponse('GET', $problemUrl, 200);

        $crawler = $this->getCurrentCrawler();
        $alertText = $crawler->filterXPath('//div[contains(@class, "alert")]')->first()->text();
        self::assertStringStartsWith('Cannot edit problem, it belongs to locked contest', $alertText);

        $titles = $crawler->filter('div.button-row a[title], div.button-row button[title]')->each(
            fn(Crawler $node, $i) => $node->attr('title')
        );
        $expectedTitles = [
            'Judge remaining testcases',
            'Export',
        ];
        self::assertTrue(array_intersect($titles, $expectedTitles) == $expectedTitles);
        $unexpectedTitles = [
            'Edit',
            'Delete',
        ];
        self::assertTrue(array_intersect($titles, $unexpectedTitles) == []);
    }

    public function testMultiDeleteProblems(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);

        // Get a contest to associate problems with
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        self::assertNotNull($contest, 'Demo contest not found.');

        // Create some problems to delete
        $problemsData = [
            ['name' => 'Problem 1 for multi-delete', 'externalid' => 'prob1md', 'shortname' => 'MDA'],
            ['name' => 'Problem 2 for multi-delete', 'externalid' => 'prob2md', 'shortname' => 'MDB'],
            ['name' => 'Problem 3 for multi-delete', 'externalid' => 'prob3md', 'shortname' => 'MDC'],
        ];

        $problemIds = [];
        $createdProblems = [];

        foreach ($problemsData as $data) {
            $problem = new Problem();
            $problem->setName($data['name']);
            $problem->setExternalid($data['externalid']);
            $em->persist($problem);

            $contestProblem = new ContestProblem();
            $contestProblem->setProblem($problem);
            $contestProblem->setContest($contest);
            $contestProblem->setShortname($data['shortname']);
            $em->persist($contestProblem);

            $createdProblems[] = $problem;
        }

        $em->flush();

        // Get the IDs of the newly created problems
        foreach ($createdProblems as $problem) {
            $problemIds[] = $problem->getExternalid();
        }

        $problem1Id = $problemIds[0];
        $problem2Id = $problemIds[1];
        $problem3Id = $problemIds[2];

        // Verify problems exist before deletion
        $this->verifyPageResponse('GET', static::$baseUrl, 200);
        foreach ([1, 2, 3] as $i) {
            self::assertSelectorExists('body:contains("Problem ' . $i . ' for multi-delete")');
        }

        // Simulate multi-delete POST request
        $this->client->request(
            'POST',
            static::getContainer()->get('router')->generate('jury_problem_delete_multiple', ['ids' => [$problem1Id, $problem2Id]]),
            [
                'submit' => 'delete' // Assuming a submit button with name 'submit' and value 'delete'
            ]
        );

        $this->checkStatusAndFollowRedirect();

        // Verify problems are deleted
        $this->verifyPageResponse('GET', static::$baseUrl, 200);
        self::assertSelectorNotExists('body:contains("Problem 1 for multi-delete")');
        self::assertSelectorNotExists('body:contains("Problem 2 for multi-delete")');
        // Problem 3 should still exist
        self::assertSelectorExists('body:contains("Problem 3 for multi-delete")');

        // Verify problem 3 can still be deleted individually
        $this->verifyPageResponse('GET', static::$baseUrl . '/' . $problem3Id . static::$delete, 200);
        $this->client->submitForm('Delete', []);
        $this->checkStatusAndFollowRedirect();
        $this->verifyPageResponse('GET', static::$baseUrl, 200);
    }

    public function testDeleteProblemWithSubmissionsAndRuns(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();

        // 1. Load fixture with judging runs attached to testcases and judgings
        $this->loadFixture(PreviousSubmissionTestcaseRunsFixture::class);

        // 2. Also submit via service to create queue tasks & judge tasks
        $this->addSubmission('DOMjudge', 'hello');

        // 3. Verify the problem exists and has dependent data
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $problem = $em->getRepository(Problem::class)->findOneBy(['name' => 'Hello World']);
        self::assertNotNull($problem);
        $probId = $problem->getExternalid();

        // 4. Request the delete confirmation page and submit the deletion
        $this->verifyPageResponse('GET', "/jury/problems/$probId/delete", 200);
        $this->client->submitForm('Delete', []);

        // 5. Follow redirect and assert problem was cleanly removed
        $this->checkStatusAndFollowRedirect();
        $this->verifyPageResponse('GET', static::$baseUrl, 200);
        self::assertSelectorNotExists('body:contains("Hello World")');
        self::assertNull($em->getRepository(Problem::class)->findOneBy(['name' => 'Hello World']));
    }

    public function testToggleAllowSubmitWithLongExternalId(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $problem = $em->getRepository(Problem::class)->findOneBy(['externalid' => 'hello']);
        // Twice this ID plus the separator does not fit in auditlog.dataid (64 characters).
        $probId = 'hello-world-problem-with-long-external-id';
        $problem->setExternalid($probId);
        $em->flush();
        $contestId = $contest->getExternalid();

        $this->client->request('POST', "/jury/problems/$contestId/$probId/toggle/submit", ['value' => false]);
        self::assertSame(302, $this->client->getResponse()->getStatusCode());

        $em->clear();
        $contestProblem = $em->getRepository(ContestProblem::class)->findByProblemAndContest($contestId, $probId);
        self::assertFalse($contestProblem->getAllowSubmit());
        /** @var AuditLog $auditLog */
        $auditLog = $em->getRepository(AuditLog::class)->findOneBy(
            ['datatype' => 'contest_problem', 'action' => 'set allow submit'],
            ['logid' => 'DESC']
        );
        self::assertSame("$contestId, $probId", $auditLog->getDataid());
        self::assertSame('no', $auditLog->getExtrainfo());
    }

    /**
     * Test that the jury sees the verdicts in the problem statistics of the problemset,
     * also while the scoreboard is frozen, while still showing the freeze marker on the axis.
     */
    public function testProblemsetStatisticsIgnoreFreeze(): void
    {
        // Three correct and three incorrect submissions in five bins, of which the last
        // four are frozen for the public.
        $this->loadFixture(SampleSubmissionsInBucketsFixture::class);

        $crawler = $this->client->request('GET', '/jury/problems/problemset');
        self::assertResponseIsSuccessful();

        self::assertCount(3, $crawler->filter('.problem-stats-bar.bar-correct'));
        self::assertCount(3, $crawler->filter('.problem-stats-bar.bar-incorrect'));
        self::assertCount(0, $crawler->filter('.problem-stats-bar.bar-frozen'));
        self::assertSame(
            ['grid-column: 50'],
            $crawler->filter('.problem-stats-freeze')->each(fn(Crawler $marker) => $marker->attr('style'))
        );
    }

    public function testProblemsetShowsSelectedContestWithoutTeamAccess(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        /** @var Contest $contest */
        $contest = $em->getRepository(Contest::class)->findOneBy(['externalid' => 'demo']);
        $contest->setOpenToAllTeams(false);
        $contest->getTeams()->clear();
        $contest->getTeamCategories()->clear();
        $em->flush();

        $crawler = $this->client->request('GET', '/jury/problems/problemset');
        self::assertResponseIsSuccessful();

        self::assertContains('Hello World', $crawler->filter('.problem-name')->each(fn(Crawler $node) => $node->text()));
    }
}
