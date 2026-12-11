<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\DataFixtures\Test\DemoPreFreezeContestFixture;
use App\DataFixtures\Test\NavigationTeamUsersFixture;
use App\Entity\Team;
use App\Entity\User;
use App\Service\ScoreboardRenderCache;
use App\Tests\Unit\BaseTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;

class ScoreboardRenderCacheControllerTest extends BaseTestCase
{
    protected static array $fixtures = [NavigationTeamUsersFixture::class, DemoPreFreezeContestFixture::class];

    protected function setUp(): void
    {
        parent::setUp();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach (['nav-alpha-user', 'nav-beta-user'] as $name) {
            $em->getRepository(User::class)->findOneBy(['username' => $name])->setLastLogin('123.45');
        }
        $em->flush();
        $this->clearScoreboardCache();
    }

    protected function tearDown(): void
    {
        try {
            $this->clearScoreboardCache();
        } finally {
            parent::tearDown();
        }
    }

    private function clearScoreboardCache(): void
    {
        $container = self::getContainer();
        $container->get('scoreboard.cache')->clear();
        (new Filesystem())->remove($container->getParameter('kernel.cache_dir') . '/scoreboard_tables');
        $container->get(ScoreboardRenderCache::class)->reset();
    }

    private function loginTeam(string $username = 'nav-alpha-user'): void
    {
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => $username]);
        $this->client->loginUser($user, 'domjudge');
        self::getContainer()->get(ScoreboardRenderCache::class)->reset();
    }

    public function testDisplayNameFlushIsVisibleOnMissAndHit(): void
    {
        // Cache the original name before the flush to verify invalidation.
        $this->client->request('GET', '/public');
        self::assertSame('miss', $this->client->getResponse()->headers->get('X-Scoreboard-Cache'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $team = $em->getRepository(Team::class)->findOneBy(['externalid' => 'nav-alpha']);
        $team->setDisplayName('Fresh scoreboard display name');
        $em->flush();
        $this->client->request('GET', '/public');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tr[data-team-id="nav-alpha"]', 'Fresh scoreboard display name');
        self::assertSame('miss', $this->client->getResponse()->headers->get('X-Scoreboard-Cache'));
        $this->client->request('GET', '/public');
        self::assertSelectorTextContains('tr[data-team-id="nav-alpha"]', 'Fresh scoreboard display name');
        self::assertSame('hit', $this->client->getResponse()->headers->get('X-Scoreboard-Cache'));
    }

    public function testCacheHitFromAnotherTeamHighlightsOnlyTheViewer(): void
    {
        $this->loginTeam();
        // Populate the shared table before checking both viewers' cache hits.
        $this->client->request('GET', '/team/scoreboard');
        self::assertSame('miss', $this->client->getResponse()->headers->get('X-Scoreboard-Cache'));
        $this->client->request('GET', '/team/scoreboard');
        self::assertResponseIsSuccessful();
        self::assertSame('hit', $this->client->getResponse()->headers->get('X-Scoreboard-Cache'));
        self::assertSelectorCount(1, 'tr.scorethisisme');
        self::assertSelectorExists('tr.scorethisisme[data-team-id="nav-alpha"]');
        self::assertSelectorNotExists('tr.scorethisisme[data-team-id="nav-beta"]');
        $this->loginTeam('nav-beta-user');
        $this->client->request('GET', '/team/scoreboard');
        self::assertResponseIsSuccessful();
        self::assertSame('hit', $this->client->getResponse()->headers->get('X-Scoreboard-Cache'));
        self::assertSelectorCount(1, 'tr.scorethisisme');
        self::assertSelectorExists('tr.scorethisisme[data-team-id="nav-beta"]');
        self::assertSelectorNotExists('tr.scorethisisme[data-team-id="nav-alpha"]');
    }

    public function testFilteredScoreboardBypassesSharedTable(): void
    {
        $this->client->request('GET', '/public?filter=1&countries[]=NLD');
        self::assertResponseIsSuccessful();
        self::assertSame('bypass', $this->client->getResponse()->headers->get('X-Scoreboard-Cache'));
    }

    public function testPublicScoreboardAliasCapturesRequestVersion(): void
    {
        $this->loginTeam();
        $this->client->request('GET', '/public/scoreboard');
        self::assertResponseIsSuccessful();
        self::assertSame('miss', $this->client->getResponse()->headers->get('X-Scoreboard-Cache'));
        $this->client->request('GET', '/public/scoreboard');
        self::assertResponseIsSuccessful();
        self::assertSame('hit', $this->client->getResponse()->headers->get('X-Scoreboard-Cache'));
    }

    public function testTeamHomeDoesNotReadOrCreateVersion(): void
    {
        $this->loginTeam();
        $pool = self::getContainer()->get('scoreboard.cache');
        $pool->deleteItem('version');
        $this->client->request('GET', '/team');
        self::assertResponseIsSuccessful();
        self::assertFalse($pool->getItem('version')->isHit());
    }
}
