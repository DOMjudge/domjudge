<?php declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\DOMJudgeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class DOMJudgeServiceContestCacheTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private DOMJudgeService $dj;
    private RequestStack $requests;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->dj = self::getContainer()->get(DOMJudgeService::class);
        $this->requests = self::getContainer()->get(RequestStack::class);
        $this->requests->push(Request::create('/public'));
    }

    protected function tearDown(): void
    {
        $this->requests->pop();
        parent::tearDown();
    }

    public function testClearReloadsManagedContestsInsteadOfReturningDetachedMemo(): void
    {
        $first = $this->dj->getCurrentContests();
        self::assertArrayHasKey('demo', $first);
        self::assertSame($first, $this->dj->getCurrentContests());
        $this->em->clear();
        self::assertFalse($this->em->contains($first['demo']));
        $afterClear = $this->dj->getCurrentContests();
        self::assertArrayHasKey('demo', $afterClear);
        self::assertNotSame($first['demo'], $afterClear['demo']);
        self::assertTrue($this->em->contains($afterClear['demo']));
        self::assertSame($afterClear['demo'], $this->dj->getCurrentContest());
    }

    public function testFlushRefreshesContestMembershipInMemo(): void
    {
        $first = $this->dj->getCurrentContests();
        self::assertArrayHasKey('demo', $first);
        $first['demo']->setEnabled(false);
        $this->em->flush();
        self::assertArrayNotHasKey('demo', $this->dj->getCurrentContests());
        self::assertNull($this->dj->getCurrentContest());
    }
}
