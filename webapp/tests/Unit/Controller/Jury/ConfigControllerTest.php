<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Jury;

use App\Entity\AuditLog;
use App\Entity\Contest;
use App\Entity\Event;
use App\Service\ConfigurationService;
use App\Tests\Unit\BaseTestCase;
use App\Utils\CcsApiVersion;
use App\Utils\Utils;
use Doctrine\ORM\EntityManagerInterface;

class ConfigControllerTest extends BaseTestCase
{
    protected array $roles = ['admin'];

    /**
     * Test that configcheck page completes.
     */
    public function testConfigCheck(): void
    {
        $this->verifyPageResponse('GET', '/jury/config/check', 200);
        self::assertSelectorExists(sprintf('div.card-body:contains("You have PHP version %s.")', PHP_VERSION));
        self::assertSelectorExists('a:contains("Languages validation")');
        self::assertSelectorExists('div.card-body:contains("Validated all languages.")');

        // We've reached the end of the page.
        self::assertSelectorExists('div:contains("All checks complete.")');
        self::assertSelectorExists('details li:contains("checkTeamDuplicateNames")');
    }

    /**
     * Test that config settings page contains some expected options.
     */
    public function testConfigSettingsPresent(): void
    {
        $this->verifyPageResponse('GET', '/jury/config', 200);

        self::assertSelectorExists('a.nav-link:contains("Scoring")');

        self::assertSelectorExists('label:contains("Memory limit")');
        self::assertSelectorExists('p:contains("Maximum memory usage (in kB) by submissions. This includes the shell which starts the compiled solution and also any interpreter like the Java VM, which takes away approx. 300MB! Can be overridden per problem.")');
        $crawler = $this->getCurrentCrawler();
        $memoryLimit = $crawler->filter('input#config_memory_limit')->extract(['value']);
        self::assertEquals("2097152", $memoryLimit[0]);
    }

    /**
     * Test that a different memory limit shows up in this page.
     */
    public function testChangedMemoryLimit(): void
    {
        $this->withChangedConfiguration('memory_limit', "123456",
            function ($errors): void {
                static::assertEmpty($errors);
                $this->verifyPageResponse('GET', '/jury/config', 200);
                $crawler = $this->getCurrentCrawler();
                $memoryLimit = $crawler->filter('input#config_memory_limit')->extract(['value']);
                static::assertEquals("123456", $memoryLimit[0]);
            });
    }

    /**
     * Test that we can change a longer config value.
     */
    public function testChangedLongConfigName(): void
    {
        $this->withChangedConfiguration('config_external_contest_sources_allow_untrusted_certificates', 'on',
            function ($errors): void {
                static::assertEmpty($errors);
                $this->verifyPageResponse('GET', '/jury/config', 200);
            });
    }

    public function testChangingCcsApiVersionUpgradesEvents(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->createQueryBuilder()->delete(Event::class, 'e')->getQuery()->execute();
        $em->persist((new Event())
            ->setContest($em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']))
            ->setEventtime('100.000')
            ->setEndpointtype('contests')
            ->setEndpointid('demo')
            ->setAction('create')
            ->setContent(['id' => 'demo', 'penalty_time' => 20])
            ->setVersion(CcsApiVersion::Format_2020_03));
        $em->flush();

        $this->withChangedConfiguration('ccs_api_version', '2023-06', function (): void {
            $this->submitConfig(fn(array $config): array => ['ccs_api_version' => '2026-01'] + $config);
            $this->checkStatusAndFollowRedirect();

            self::assertSelectorExists('div.alert:contains("Upgraded the event feed of contests demo")');
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $upgraded = $em->getRepository(Event::class)->findBy(['version' => CcsApiVersion::Format_2026_01]);
            self::assertCount(1, $upgraded);
            self::assertSame(['id' => 'demo', 'penalty_time' => '0:20:00'], $upgraded[0]->getContent());
        });
    }

    /**
     * Test that an invalid memory limit produces an error
     */
    public function testChangedMemoryLimitInvalid(): void
    {
        $this->withChangedConfiguration('memory_limit', "-1",
            function ($errors): void {
                static::assertEquals(['memory_limit' => 'A positive number is required.'], $errors);
                $this->verifyPageResponse('GET', '/jury/config', 200);
                $crawler = $this->getCurrentCrawler();
                $memoryLimit = $crawler->filter('input#config_memory_limit')->extract(['value']);
                // test that it is still 20, i.e. it didn't change
                static::assertEquals("2097152", $memoryLimit[0]);
            });
    }

    public function testSaveWithoutChanges(): void
    {
        $this->submitConfig(fn(array $config): array => $config);
        $this->checkStatusAndFollowRedirect();
        self::assertSelectorExists('div.alert-warning:contains("No changes made, no changes saved.")');
    }

    public function testSaveChangedMemoryLimit(): void
    {
        $this->submitConfig(fn(array $config): array => ['memory_limit' => '123456'] + $config);
        $this->checkStatusAndFollowRedirect();
        self::assertSelectorExists('div.alert-info li:contains("memory_limit")');
        self::assertSame(123456, $this->getConfig('memory_limit'));
    }

    public function testSaveLongPrintCommand(): void
    {
        $longCommand = 'enscript -C -b "Team [teamid] ([teamname]) - [location] - [original]" -f Courier9 --highlight=[language] -p - [file] | '
            . 'lpr -P printer-with-a-long-queue-name -o sides=two-sided-long-edge -o media=A4 -o fit-to-page -o job-sheets=none '
            . '-T "DOMjudge print job for [username] in [location]"';
        self::assertGreaterThan(255, strlen($longCommand));

        $this->submitConfig(fn(array $config): array => ['print_command' => $longCommand] + $config);
        $this->checkStatusAndFollowRedirect();
        self::assertSelectorExists('div.alert-info li:contains("print_command")');
        self::assertSame($longCommand, $this->getConfig('print_command'));

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $auditLog = $em->getRepository(AuditLog::class)->findOneBy(
            ['datatype' => 'configuration', 'dataid' => 'print_command', 'action' => 'updated'],
            ['logid' => 'DESC']
        );
        self::assertNotNull($auditLog);
        self::assertSame(Utils::cutString(Utils::jsonEncode($longCommand), 254), $auditLog->getExtrainfo());
        self::assertSame(255, mb_strlen($auditLog->getExtrainfo()));
    }

    public function testSaveInvalidMemoryLimit(): void
    {
        $this->submitConfig(fn(array $config): array => ['memory_limit' => '-1'] + $config);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('a.nav-link.active:contains("Judging")');
        self::assertSelectorExists('.invalid-feedback:contains("A positive number is required.")');
        self::assertSame(2097152, $this->getConfig('memory_limit'));
    }

    public function testUncheckBoolean(): void
    {
        self::assertTrue($this->getConfig('enable_ranking'));
        $this->submitConfig(function (array $config) {
            unset($config['enable_ranking']);
            return $config;
        });
        $this->checkStatusAndFollowRedirect();
        self::assertFalse($this->getConfig('enable_ranking'));
    }

    public function testClearArrayValue(): void
    {
        self::assertNotEmpty($this->getConfig('clar_answers'));
        $this->submitConfig(function (array $config) {
            unset($config['clar_answers']);
            return $config;
        });
        $this->checkStatusAndFollowRedirect();
        self::assertSame([], $this->getConfig('clar_answers'));
    }

    public function testAddMultipleKeyValueRows(): void
    {
        $this->submitConfig(function (array $config) {
            $config['clar_categories'][5] = ['key' => 'first', 'val' => 'First'];
            $config['clar_categories'][6] = ['key' => 'second', 'val' => 'Second'];
            return $config;
        });
        $this->checkStatusAndFollowRedirect();
        self::assertSame([
            'general' => 'General issue',
            'tech' => 'Technical issue',
            'first' => 'First',
            'second' => 'Second',
        ], $this->getConfig('clar_categories'));
    }

    public function testResultsPrioStoredAsIntegers(): void
    {
        $this->submitConfig(function (array $config) {
            $config['results_prio'][0]['val'] = '50';
            return $config;
        });
        $this->checkStatusAndFollowRedirect();
        $resultsPrio = $this->getConfig('results_prio');
        self::assertSame(50, $resultsPrio['memory-limit']);
        self::assertSame(1, $resultsPrio['correct']);
    }

    public function testResultsPrioRejectsNonInteger(): void
    {
        $this->submitConfig(function (array $config) {
            $config['results_prio'][0]['val'] = 'abc';
            return $config;
        });
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('a.nav-link.active:contains("Scoring")');
        self::assertSame(99, $this->getConfig('results_prio')['memory-limit']);
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $modify
     */
    private function submitConfig(callable $modify): void
    {
        $this->verifyPageResponse('GET', '/jury/config', 200);
        $form = $this->getCurrentCrawler()->selectButton('Save all changes')->form();
        $values = $form->getPhpValues();
        $values['config'] = $modify($values['config']);
        $this->client->request($form->getMethod(), $form->getUri(), $values);
    }

    private function getConfig(string $name): mixed
    {
        return self::getContainer()->get(ConfigurationService::class)->get($name);
    }
}
