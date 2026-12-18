<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Team;

use App\DataFixtures\Test\DemoPreStartContestFixture;
use App\Entity\ContestProblem;
use App\Tests\Unit\BaseTestCase;
use Doctrine\ORM\EntityManagerInterface;

class ClarificationControllerTest extends BaseTestCase
{
    protected array $roles = ['team'];

    public function testClarificationRequest(): void
    {
        $this->verifyPageResponse('GET', '/team', 200);

        $link = $this->verifyLinkToURL('Request clarification', 'http://localhost/team/clarifications/add');
        $this->client->click($link);

        $this->client->submitForm('Send', [
            'team_clarification[subject]' => 'demo|boolfind',
            'team_clarification[message]' => "I don't understand this problem",
        ]);

        $this->verifyRedirectToURL('http://localhost/team');

        // Now check if we actually have this clarification.
        self::assertSelectorExists('html:contains("C")');
        self::assertSelectorExists('html:contains("I don\'t understand this problem")');
    }

    public function testClarificationsByProblemAccessControl(): void
    {
        $this->verifyPageResponse('GET', '/team/clarifications/by-problem/hello', 200);

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(ContestProblem::class)->findByProblemAndContest('demo', 'hello')->setAllowSubmit(false);
        $em->flush();

        $this->verifyPageResponse('GET', '/team/clarifications/by-problem/hello', 404);

        $em->getRepository(ContestProblem::class)->findByProblemAndContest('demo', 'hello')->setAllowSubmit(true);
        $em->flush();
        $this->loadFixture(DemoPreStartContestFixture::class);

        $this->verifyPageResponse('GET', '/team/clarifications/by-problem/hello', 404);
    }
}
