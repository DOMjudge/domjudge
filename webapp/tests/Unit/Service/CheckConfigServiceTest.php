<?php declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Judgehost;
use App\Service\CheckConfigService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class CheckConfigServiceTest extends KernelTestCase
{
    public function testJudgehostMultiple(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $service = $container->get(CheckConfigService::class);

        $em->createQueryBuilder()->update(Judgehost::class, 'j')->set('j.enabled', '0')->getQuery()->execute();
        self::assertJudgehostMultipleResult('O', $service);

        $hosts = [];
        foreach ([
            ['check-a', 'machine-a ', true],
            ['check-b', 'machine-b', true],
            ['check-disabled', 'machine-a', false],
            ['check-unknown-a', 'Failed-reading', true],
            ['check-unknown-b', 'Failed-reading', true],
            ['check-empty-a', '', true],
            ['check-empty-b', '', true],
        ] as [$hostname, $hardwareid, $enabled]) {
            $hosts[$hostname] = (new Judgehost())->setHostname($hostname)->setHardwareid($hardwareid)->setEnabled($enabled);
            $em->persist($hosts[$hostname]);
        }
        $em->flush();
        self::assertJudgehostMultipleResult('O', $service);

        $hosts['check-c'] = (new Judgehost())->setHostname('check-c')->setHardwareid('machine-a');
        $hosts['check-d'] = (new Judgehost())->setHostname('check-d')->setHardwareid('machine-b');
        $em->persist($hosts['check-c']);
        $em->persist($hosts['check-d']);
        $em->flush();
        $result = $service->checkJudgehostMultiple();
        self::assertSame('W', $result->result);
        self::assertSame('Judgehosts', $result->caption);
        self::assertTrue($result->escape);
        foreach (['check-a', 'check-b', 'check-c', 'check-d'] as $hostname) {
            self::assertStringContainsString(
                sprintf('[%s](/jury/judgehosts/%d)', $hostname, $hosts[$hostname]->getJudgehostid()),
                $result->desc
            );
        }
        self::assertStringContainsString('(hardwareID: machine-a)', $result->desc);
        self::assertStringContainsString('(hardwareID: machine-b)', $result->desc);
        self::assertStringNotContainsString('check-disabled', $result->desc);
        self::assertStringNotContainsString('check-unknown-a', $result->desc);
        self::assertStringNotContainsString('check-empty-a', $result->desc);
    }

    private static function assertJudgehostMultipleResult(string $expected, CheckConfigService $service): void
    {
        self::assertSame($expected, $service->checkJudgehostMultiple()->result);
    }
}
