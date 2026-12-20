<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Team;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Entity\Clarification;
use App\Entity\Contest;
use App\Entity\Problem;
use App\Entity\Team;
use App\Tests\Unit\BaseTestCase;
use App\Utils\Utils;
use Doctrine\ORM\EntityManagerInterface;
use Generator;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class MiscControllerTest extends BaseTestCase
{
    protected array $roles = ['team'];

    private const PRINT_COMMAND = 'echo [language] && /bin/cat [file]';

    public function testTeamRedirectToLogin(): void
    {
        // Log out, we are testing public functionality.
        $this->logOut();

        $this->verifyPageResponse('GET', '/team', 302, 'http://localhost/login');
    }

    /**
     * Test the login process for teams.
     */
    public function testLogin(): void
    {
        // Log out, we are testing log in functionality.
        $this->logOut();

        // Make sure the user has the correct permissions.
        $this->setupUser();

        // Test incorrect and correct password.
        $this->loginHelper('demo', 'foo', 'http://localhost/login', 401);
        $this->loginHelper('demo', 'demo', 'http://localhost/team', 200);
    }

    /**
     * Test that the team overview page contains the correct data for normal
     * and AJAX requests.
     */
    #[DataProvider('ajaxProvider')]
    public function testTeamOverviewPage(bool $ajax): void
    {
        $this->verifyPageResponse('GET', '/team', 200, null, $ajax);

        self::assertSelectorExists('html:contains("Example teamname")');

        $h1s = $this->getCurrentCrawler()->filter('h1')->extract(['_text']);
        self::assertEquals('Submissions', $h1s[0]);
        self::assertEquals('Clarifications', $h1s[1]);
        self::assertEquals('Clarification Requests', $h1s[2]);
    }

    public static function ajaxProvider(): Generator
    {
        yield [false];
        yield [true];
    }

    public function testPrintingDisabledTeamMenu(): void
    {
        $this->verifyPageResponse('GET', '/team', 200);
        self::assertSelectorNotExists('a:contains("Print")');
    }

    /**
     * Test that if printing is disabled, we get access denied exception.
     * when visiting the print page.
     */
    public function testPrintingDisabledAccessDenied(): void
    {
        $this->verifyPageResponse('GET', '/team/print', 403);
    }

    /**
     * Test that when printing is enabled the link is shown.
     */
    public function testPrintingEnabledTeamMenu(): void
    {
        $this->withChangedConfiguration('print_command', self::PRINT_COMMAND,
            function (): void {
                $this->verifyPageResponse('GET', '/team', 200);
                static::assertSelectorExists('a:contains("Print")');
            });
    }

    /**
     * Test that if printing is enabled, we can actually print something.
     */
    public function testPrintingEnabledSubmitForm(): void
    {
        $this->withChangedConfiguration('print_command', self::PRINT_COMMAND,
            function (): void {
                $this->client->request('GET', '/team/print');

                $testFile = __DIR__ . '/MiscControllerTest.php';
                $code     = new UploadedFile($testFile, 'test.kt');

                $crawler = $this->client->submitForm('Print code', [
                    'print[code]' => $code,
                    'print[langid]' => 'kotlin',
                ]);

                static::assertSelectorTextContains('div.alert.alert-success',
                    'File has been sent to the printer.');

                $text = trim($crawler->filter('pre')->text(null, false));
                static::assertStringStartsWith('kotlin', $text);
                static::assertStringEndsWith(
                    trim(file_get_contents($testFile)), $text);
            });
    }

    /**
     * Test that it is possible to change contests.
     */
    #[DataProvider('withReferrerProvider')]
    public function testChangeContest(bool $withReferrer): void
    {
        $start       = (int)floor(microtime(true) - 1800);
        $startString = date('Y-m-d H:i:s ',
                $start) . date_default_timezone_get();

        // Create a second contest.
        $contest = new Contest();
        $contest
            ->setName('Test contest for switching')
            ->setShortname('switch')
            ->setStarttimeString($startString)
            ->setStarttime($start)
            ->setActivatetimeString('-01:00')
            ->setEndtimeString('+05:00')
            ->setFreezetimeString('+04:00');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($contest);
        $em->flush();

        $this->logIn();

        $crawler = $this->client->request('GET', '/team/scoreboard');

        // TODO: Enable again when unit tests are rewritten
        $this->markTestSkipped('Needs to be rewritten to handle different DB states.');
//        // Verify we are on the demo contest.
//        self::assertSelectorTextContains('.card-header span', 'Demo contest');
//
//        if ($withReferrer) {
//            // Now click the change contest menu item.
//            $link = $crawler->filter('a.dropdown-item:contains("switch")')->link();
//
//            $this->client->click($link);
//        } else {
//            // Make sure to clear the history, so we do not have a referrer.
//            $this->client->getHistory()->clear();
//            $this->client->request('GET', '/team/change-contest/' . $contest->getCid());
//        }
//
//        $this->client->checkStatusAndFollowRedirect();
//
//        // Check that we are still on the scoreboard.
//        if ($withReferrer) {
//            self::assertEquals('http://localhost/team/scoreboard',
//                               $this->client->getRequest()->getUri());
//        } else {
//            self::assertEquals('http://localhost/team',
//                               $this->client->getRequest()->getUri());
//
//            // Go to the scoreboard again.
//            $this->client->request('GET', '/team/scoreboard');
//        }
//
//        // And check that the contest has changed.
//        self::assertSelectorTextContains('.card-header span', 'Test contest for switching');
    }

    public static function withReferrerProvider(): Generator
    {
        yield [true];
        yield [false];
    }

    /**
     * Test that no docs.yaml does not show docs link.
     */
    public function testDocsNoDocs(): void
    {
        $this->verifyPageResponse('GET', '/team', 200);

        self::assertSelectorNotExists('a:contains("Docs")');
    }

    /**
     * Jury and admin users are not restricted by the clarification query
     * builder, but their own team page should still only show the
     * clarifications their team is allowed to see.
     */
    public function testTeamOverviewHidesClarificationsForOtherTeams(): void
    {
        // `team` is needed to reach /team at all, `admin` to be exempt from the
        // restriction the clarification query builder applies to teams: that
        // exemption is exactly what this page has to compensate for.
        $this->roles = ['admin', 'team'];
        $this->logOut();
        $this->logIn();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $otherTeam = $em->getRepository(Team::class)->findOneBy(['name' => 'DOMjudge']);
        $problem = $em->getRepository(Problem::class)->findOneBy(['externalid' => 'hello']);

        $clarification = (new Clarification())
            ->setExternalid('for-the-other-team')
            ->setContest($contest)
            ->setSubmittime(Utils::now())
            ->setRecipient($otherTeam)
            ->setJuryMember('admin')
            ->setProblem($problem)
            ->setBody('This message is only meant for the other team')
            ->setAnswered(true);
        $em->persist($clarification);
        $em->flush();

        $this->verifyPageResponse('GET', '/team', 200);
        self::assertSelectorTextNotContains('body', 'This message is only meant for the other team');
    }

    public function testScoreboardSubmissionsBlockedWhenRankingDisabled(): void
    {
        $this->withChangedConfiguration('enable_ranking', false, function (): void {
            $this->verifyPageResponse('GET', '/team/scoreboard/submissions/team/exteam/problem/hello', 400);
            $this->verifyPageResponse('GET', '/team/scoreboard/submissions-data/team/exteam/problem/hello.json', 400);
        });
    }
}
