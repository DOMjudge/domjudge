<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Jury;

use PHPUnit\Framework\Attributes\DataProvider;
use App\DataFixtures\Test\ClarificationFixture;
use App\DataFixtures\Test\DemoPreStartContestFixture;
use App\DataFixtures\Test\NonSortOrderTeamCategoryFixture;
use App\Tests\Unit\BaseTestCase;
use Generator;

class ImportExportControllerTest extends BaseTestCase
{
    protected array $roles = ['admin'];

    /**
     * Test that the basic building blocks of the index page are there.
     */
    public function testIndexBasic(): void
    {
        $this->verifyPageResponse('GET', '/jury/import-export', 200);

        $sections = ['Problems', 'Contests', 'Teams & groups', 'Results'];
        foreach ($sections as $section) {
            self::assertSelectorExists(sprintf('h2:contains("%s")', $section));
        }
    }

    /**
     * Test that the expected contest dropdowns on the index page are present.
     */
    #[DataProvider('provideContests')]
    public function testIndexContestDropdowns(string $contest): void
    {
        $this->verifyPageResponse('GET', '/jury/import-export', 200);

        self::assertSelectorExists(sprintf('select#problem_upload_contest > option:contains("%s")', $contest));
        self::assertSelectorExists(sprintf('select#contest_export_contest > option:contains("%s")', $contest));
    }

    public static function provideContests(): Generator
    {
        yield ['Demo contest'];
    }

    public function provideSortOrders(): Generator
    {
        yield ['0'];
        yield ['1'];
    }

    /**
     * Test that submit buttons show an icon.
     */
    public function testIndexButtonsHaveIcons(): void
    {
        $this->loadFixture(NonSortOrderTeamCategoryFixture::class);

        $this->verifyPageResponse('GET', '/jury/import-export', 200);

        self::assertSelectorExists('select#export_results_sortorder > option[data-categories*="Participants"]');
        self::assertSelectorNotExists('select#export_results_sortorder > option[data-categories*="Category for color"]');
    }

    /**
     * Test that only scoring categories appear in the export results type
     */
    public function testIndexCategoriesScoringOnly(): void
    {
        $this->verifyPageResponse('GET', '/jury/import-export', 200);

        self::assertSelectorExists('button#problem_upload_upload i.fa.fa-upload');
        self::assertSelectorExists('button#contest_export_export i.fa.fa-download');
    }

    /**
     * Test export of contest.yaml.
     */
    #[DataProvider('provideContestYamlContents')]
    public function testContestExport(string $cid, string $expectedYaml): void
    {
        $this->loadFixtures([DemoPreStartContestFixture::class]);
        $this->verifyPageResponse('GET', '/jury/import-export', 200);
        $this->client->submitForm('contest_export_export', ['contest_export[contest]'=>$cid]);
        static::assertEquals($expectedYaml, $this->client->getInternalResponse()->getContent());
    }

    public static function provideContestYamlContents(): Generator
    {
        $year = (int)date('Y')+1;
        $pastYear = date('Y');
        $yaml =<<<HEREDOC
id: demo
formal_name: 'Demo contest'
name: demo
start_time: '{$year}-01-01T08:00:00+00:00'
end_time: '+5:00:00'
duration: '5:00:00.000'
penalty_time: '0:20:00'
activate_time: '{$pastYear}-01-01T08:00:00+00:00'
scoreboard_type: pass-fail
medals:
    enabled: true
    gold: 4
    silver: 4
    bronze: 4
scoreboard_freeze_time: '+04:00:00'
scoreboard_freeze_duration: '1:00:00'

HEREDOC;
        yield ["demo", $yaml];
    }

    /**
     * Test export of problems.yaml.
     */
    public function testProblemsExport(): void
    {
        $this->loadFixtures([DemoPreStartContestFixture::class]);
        $this->verifyPageResponse('GET', '/jury/import-export', 200);
        $this->client->submitForm('problems_export_export', ['problems_export[contest]' => 'demo']);
        $expectedYaml = <<<'HEREDOC'
-
    id: hello
    label: A
    name: 'Hello World'
    time_limit: 5.0
    color: mediumpurple
    rgb: '#9486EA'
-
    id: fltcmp
    label: B
    name: 'Float special compare test'
    time_limit: 5.0
    color: orangered
    rgb: '#E93603'
-
    id: boolfind
    label: C
    name: 'Boolean switch search'
    time_limit: 5.0
    color: saddlebrown
    rgb: '#9B630C'
-
    id: jumble
    label: D
    name: 'Jumble words'
    time_limit: 5.0
    color: indigo
    rgb: '#541298'
-
    id: hangman
    label: E
    name: Hangman
    time_limit: 1.0
    color: chartreuse
    rgb: '#6f0'

HEREDOC;
        static::assertEquals($expectedYaml, $this->client->getInternalResponse()->getContent());
    }

    /**
     * Test export of groups.tsv and teams.tsv.
     */
    #[DataProvider('provideTsvContents')]
    public function testGroupsTeamsTsvExport(string $linkname, string $expectedData): void
    {
        $this->verifyPageResponse('GET', '/jury/import-export', 200);
        $link = $this->getCurrentCrawler()->filter($linkname)->link();
        $this->client->click($link);

        static::assertEquals($expectedData, $this->client->getInternalResponse()->getContent());
    }

    public static function provideTsvContents(): Generator
    {
        yield ['a:contains("teams.tsv")', 'teams	1
exteam	exteam	participants	Example teamname	Utrecht University	UU	NLD	utrecht
'];
        yield ['a:contains("groups.tsv")', 'groups	1
self-registered	Self-Registered
participants	Participants
observers	Observers
'];
    }

    /**
     * Test export of groups.json, organizations.json, teams.json, and accounts.json.
     */
    #[DataProvider('provideJsonExportLinks')]
    public function testJsonExport(string $linkText, string $expectedId): void
    {
        $this->verifyPageResponse('GET', '/jury/import-export', 200);
        $link = $this->getCurrentCrawler()->filter(sprintf('a:contains("%s")', $linkText))->link();
        $this->client->click($link);

        $response = $this->client->getInternalResponse();
        self::assertEquals(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertContains($expectedId, array_column($data, 'id'));
    }

    public static function provideJsonExportLinks(): Generator
    {
        yield ['groups.json', 'participants'];
        yield ['organizations.json', 'utrecht'];
        yield ['teams.json', 'exteam'];
        yield ['accounts.json', 'admin'];
    }

    /**
     * Test export of clarifications.html.
     */
    public function testClarificationsHtmlExport(): void
    {
        $this->loadFixture(ClarificationFixture::class);
        $this->verifyPageResponse('GET', '/jury/import-export', 200);
        $link = $this->getCurrentCrawler()->filter('a:contains("clarifications.html")')->link();
        $this->client->click($link);
        self::assertSelectorExists('h1:contains("Clarifications for Demo contest")');
        self::assertSelectorExists('td:contains("Example teamname")');
        self::assertSelectorExists('td:contains("A: Hello World")');
        self::assertSelectorExists('div:contains("Is it necessary to read the problem statement carefully?")');
        self::assertSelectorExists('div:contains("Lunch is served")');
    }

    /**
     * Test export of results.html
     */
    #[DataProvider('provideResultsHtmlExport')]
    public function testResultsHtmlExport(bool $individuallyRanked, bool $honors, string $format): void
    {
        $this->loadFixture(ClarificationFixture::class);
        $this->verifyPageResponse('GET', '/jury/import-export', 200);
        $this->client->submitForm('export_results_export', [
            'export_results[sortorder]' => 0,
            'export_results[individually_ranked]' => (int)$individuallyRanked,
            'export_results[honors]' => (int)$honors,
            'export_results[format]' => $format,
        ]);
        self::assertSelectorExists('h1:contains("Results for Demo contest")');
        self::assertSelectorExists('th:contains("A: Hello World")');
        self::assertSelectorExists('td:contains("Example teamname")');
    }

    public static function provideResultsHtmlExport(): Generator
    {
        yield [true, true, 'html_inline'];
        yield [true, false, 'html_inline'];
        yield [false, true, 'html_inline'];
        yield [false, true, 'html_inline'];
        yield [true, true, 'html_download'];
        yield [true, false, 'html_download'];
        yield [false, true, 'html_download'];
        yield [false, true, 'html_download'];
    }

    /**
     * Test export of results.tsv
     */
    #[DataProvider('provideResultsTsvExport')]
    public function testResultsTsvExport(
        int $sortOrder,
        bool $individuallyRanked,
        bool $honors,
        string $expectedData
    ): void {
        $this->loadFixture(ClarificationFixture::class);
        $this->verifyPageResponse('GET', '/jury/import-export', 200);
        $this->client->submitForm('export_results_export', [
            'export_results[sortorder]' => $sortOrder,
            'export_results[individually_ranked]' => (int)$individuallyRanked,
            'export_results[honors]' => (int)$honors,
            'export_results[format]' => 'tsv',
        ]);

        static::assertEquals($expectedData, $this->client->getInternalResponse()->getContent());
    }

    public static function provideResultsTsvExport(): Generator
    {
        yield [0, true, true,  "results	1\nexteam		Honorable	0	0	0	\nnav-alpha		Honorable	0	0	0	\nnav-beta		Honorable	0	0	0	\nnav-gamma		Honorable	0	0	0	\n"];
        yield [0, true, false, "results	1\nexteam		Honorable	0	0	0	\nnav-alpha		Honorable	0	0	0	\nnav-beta		Honorable	0	0	0	\nnav-gamma		Honorable	0	0	0	\n"];
        yield [0, false, true, "results	1\nexteam		Honorable	0	0	0	\nnav-alpha		Honorable	0	0	0	\nnav-beta		Honorable	0	0	0	\nnav-gamma		Honorable	0	0	0	\n"];
        yield [0, false, true, "results	1\nexteam		Honorable	0	0	0	\nnav-alpha		Honorable	0	0	0	\nnav-beta		Honorable	0	0	0	\nnav-gamma		Honorable	0	0	0	\n"];
        yield [1, true, true,  "results	1\n"];
        yield [1, true, false, "results	1\n"];
        yield [1, false, true, "results	1\n"];
        yield [1, false, true, "results	1\n"];
    }
}
