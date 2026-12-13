<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\API;

use App\DataFixtures\Test\DummyProblemFixture;
use App\DataFixtures\Test\LockedContestFixture;
use App\Entity\Problem;
use Doctrine\ORM\EntityManagerInterface;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;

class ProblemControllerAdminTest extends ProblemControllerTest
{
    protected ?string $apiUser = 'admin';

    protected function setUp(): void
    {
        // When queried as admin, extra information is returned about each problem.
        $this->expectedObjects['boolfind']['test_data_count'] = 10;
        $this->expectedObjects['fltcmp']['test_data_count'] = 1+3; // 1 sample, 3 secret cases
        $this->expectedObjects['hello']['test_data_count'] = 1;
        $this->expectedObjects['jumble']['test_data_count'] = 3+15;
        $this->expectedObjects['hangman']['test_data_count'] = 1+7;
        parent::setUp();
    }

    #[DataProvider('provideLimitsInStrictMode')]
    public function testLimitsInStrictMode(string $ccsApiVersion, bool $expectLimits): void
    {
        $this->withChangedConfiguration('ccs_api_version', $ccsApiVersion, function () use ($expectLimits): void {
            $url = $this->helperGetEndpointURL($this->apiEndpoint, 'hello') . '?strict=true';
            $problem = $this->verifyApiJsonResponse('GET', $url, 200, $this->apiUser);
            foreach (['memory_limit', 'output_limit', 'code_limit'] as $field) {
                self::assertSame($expectLimits, array_key_exists($field, $problem), $field);
            }
        });
    }

    public static function provideLimitsInStrictMode(): Generator
    {
        yield ['2023-06', false];
        yield ['2026-01', true];
    }

    public function testAddJson(): void
    {
        $json = <<<EOF
[
    {
        "color": "greenyellow",
        "externalid": "ascendingphoto",
        "id": "ascendingphoto",
        "label": "F",
        "name": "Ascending Photo",
        "ordinal": 0,
        "rgb": "#aeff21",
        "test_data_count": 26,
        "time_limit": 3.0
    },
    {
        "color": "blueviolet",
        "externalid": "boss",
        "id": "boss",
        "label": "G",
        "name": "Boss Battle",
        "ordinal": 1,
        "rgb": "#5b29ff",
        "test_data_count": 28,
        "time_limit": 2.0
    },
    {
        "color": "hotpink",
        "externalid": "connect",
        "id": "connect",
        "label": "H",
        "name": "Connect the Dots",
        "ordinal": 2,
        "rgb": "#ff4fa7",
        "test_data_count": 34,
        "time_limit": 2.0
    }
]
EOF;

        $url = $this->helperGetEndpointURL($this->apiEndpoint) . '/add-data';
        $tempJsonFile = tempnam(sys_get_temp_dir(), "/problems-json-");
        file_put_contents($tempJsonFile, $json);
        $jsonFile = new UploadedFile($tempJsonFile, 'problems.json');
        $ids = $this->verifyApiJsonResponse('POST', $url, 200, $this->apiUser, [], ['data' => $jsonFile]);
        unlink($tempJsonFile);

        self::assertIsArray($ids);

        $expectedProblems = ['F' => 'ascendingphoto', 'G' => 'boss', 'H' => 'connect'];

        // First clear the entity manager to have all data.
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $addedProblems = [];

        // Now load the problems with the given IDs.
        foreach ($ids as $id) {
            $problem = static::getContainer()->get(EntityManagerInterface::class)->getRepository(Problem::class)->findOneBy(['externalid' => $id]);
            $addedProblems[$problem->getContestProblems()->first()->getShortName()] = $problem->getExternalid();
        }

        self::assertEquals($expectedProblems, $addedProblems);
    }

    public function testDelete(): void
    {
        // Check that we can delete the problem
        $url = $this->helperGetEndpointURL($this->apiEndpoint) . '/fltcmp';
        $this->verifyApiJsonResponse('DELETE', $url, 204, $this->apiUser);

        // Check that we now have four problems left
        $indexUrl = $this->helperGetEndpointURL($this->apiEndpoint);
        $problems = $this->verifyApiJsonResponse('GET', $indexUrl, 200, $this->apiUser);
        self::assertCount(4, $problems);
    }

    public function testDeleteNotFound(): void
    {
        // Check that we can delete the problem
        $url = $this->helperGetEndpointURL($this->apiEndpoint) . '/6';
        $this->verifyApiJsonResponse('DELETE', $url, 404, $this->apiUser);
    }

    public function testAdd(): void
    {
        $this->loadFixture(DummyProblemFixture::class);

        $body = [
            'label'        => 'newproblem',
            'points'       => 3,
            'rgb'          => '#013370',
            'allow_submit' => true,
            'allow_judge'  => true,
        ];

        $problemId = $this->resolveReference(DummyProblemFixture::class . ':0');
        $problemId = $this->resolveEntityId(Problem::class, (string)$problemId);

        // Check that we can not add any problem
        $url             = $this->helperGetEndpointURL($this->apiEndpoint) . '/' . $problemId;
        $problemResponse = $this->verifyApiJsonResponse('PUT', $url, 200, $this->apiUser, $body);

        $expected = [
            'id'         => $problemId,
            'ordinal'    => 5, // `newproblem` comes after `boolfind`, `fltcmp`, `hangman`, `hello` and `jumble`
            'time_limit' => 2,
            'name'       => 'Dummy problem',
            'label'      => $body['label'],
            'color'      => 'midnightblue', // Closest to #013370
            'rgb'        => $body['rgb'],
        ];

        foreach ($expected as $key => $value) {
            self::assertArrayHasKey($key, $problemResponse);
            self::assertEquals($value, $problemResponse[$key], "$key has correct value");
        }

        // Check that we now have six problems
        $indexUrl = $this->helperGetEndpointURL($this->apiEndpoint);
        $problems = $this->verifyApiJsonResponse('GET', $indexUrl, 200, $this->apiUser);
        self::assertCount(6, $problems);
    }

    public function testAddNotFound(): void
    {
        // Check that we can delete the problem
        $url = $this->helperGetEndpointURL($this->apiEndpoint) . '/notfound';
        $response = $this->verifyApiJsonResponse('PUT', $url, 404, $this->apiUser, ['label' => 'dummy']);
        self::assertEquals("Object with ID 'notfound' not found", $response['message']);
    }

    public function testAddExisting(): void
    {
        $this->loadFixture(DummyProblemFixture::class);

        // Check that we can not add a problem that is already added
        $url = $this->helperGetEndpointURL($this->apiEndpoint) . '/fltcmp';
        $response = $this->verifyApiJsonResponse('PUT', $url, 400, $this->apiUser, ['label' => 'dummy']);
        self::assertEquals('Problem already linked to contest', $response['message']);
    }

    public function testAddToLocked(): void
    {
        $this->loadFixture(LockedContestFixture::class);
        $this->loadFixture(DummyProblemFixture::class);

        $body = [
            'label'        => 'newproblem',
            'points'       => 3,
            'rgb'          => '#013370',
            'allow_submit' => true,
            'allow_judge'  => true,
        ];

        $problemId = $this->resolveReference(DummyProblemFixture::class . ':0');
        $problemId = $this->resolveEntityId(Problem::class, (string)$problemId);

        $url = $this->helperGetEndpointURL($this->apiEndpoint) . '/' . $problemId;
        $problemResponse = $this->verifyApiJsonResponse('PUT', $url, 403, $this->apiUser, $body);
        self::assertStringContainsString('Contest is locked', $problemResponse['message']);
    }

    public function testDeleteFromLocked(): void
    {
        $this->loadFixture(LockedContestFixture::class);

        // Check that we cannot delete the problem.
        $url = $this->helperGetEndpointURL($this->apiEndpoint) . '/fltcmp';
        $problemResponse = $this->verifyApiJsonResponse('DELETE', $url, 403, $this->apiUser);
        self::assertStringContainsString('Contest is locked', $problemResponse['message']);
    }

    public function testExportProblem(): void
    {
        $url = $this->helperGetEndpointURL($this->apiEndpoint, 'hello') . '/export';
        $zipContent = $this->verifyApiResponse('GET', $url, 200, $this->apiUser, attachment: true);
        self::assertNotEmpty($zipContent);

        $tmpFile = tempnam(sys_get_temp_dir(), 'domjudge-api-export-');
        self::assertNotFalse($tmpFile);
        try {
            file_put_contents($tmpFile, $zipContent);
            $zip = new ZipArchive();
            self::assertTrue($zip->open($tmpFile));
            $problemYaml = $zip->getFromName('problem.yaml');
            self::assertNotFalse($problemYaml);
            self::assertStringContainsString('time_limit:', $problemYaml);
            self::assertFalse($zip->getFromName('domjudge-problem.ini'));
            $zip->close();
        } finally {
            unlink($tmpFile);
        }
    }

    public function testExportProblemNotFound(): void
    {
        $url = $this->helperGetEndpointURL($this->apiEndpoint, 'notfound') . '/export';
        $this->verifyApiJsonResponse('GET', $url, 404, $this->apiUser);
    }
}
