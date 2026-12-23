<?php declare(strict_types=1);

namespace App\Tests\Unit\Controller\Jury;

use App\DataFixtures\Test\UnjudgedSubmissionFixture;
use App\DataFixtures\Test\PreviousSubmissionTestcaseRunsFixture;
use App\DataFixtures\Test\SampleSubmissionsThreeTriesCorrectFixture;
use App\Entity\Contest;
use App\Entity\ContestProblemsetContent;
use App\Entity\JudgeTask;
use App\Entity\QueueTask;
use App\Entity\ScoreboardType;
use App\Entity\Team;
use App\Service\ScoreboardService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ContestControllerTest extends JuryControllerTestCase
{
    protected static string  $identifyingEditAttribute = 'shortname';
    protected static ?string $defaultEditEntityName    = 'demo';
    protected static string  $baseUrl                  = '/jury/contests';
    protected static array   $exampleEntries           = ['Demo contest'];
    protected static string  $shortTag                 = 'contest';
    protected static array   $deleteEntities           = ['Demo contest'];
    protected static string  $deleteEntityIdentifier   = 'name';
    protected static string  $getIDFunc                = 'getExternalid';
    protected static string  $className                = Contest::class;
    protected static array $DOM_elements               = ['h1'                            => ['admin' => ['Current contests', 'All available contests'],
                                                                                              'jury'  => []],
                                                          'a.btn[title="Import contest"]' => ['admin' => [" Import contest"],'jury'=>[]]];
    protected static ?array $deleteExtra               = ['pageurl'   => '/jury/contests/demo',
                                                          'deleteurl' => '/jury/contests/demo/problems/boolfind/delete',
                                                          'selector'  => 'Boolean switch search',
                                                          'fixture'   => null];
    protected static string $addForm                   = 'contest[';
    protected static ?string $addPlus                  = 'problems';
    protected static array $addEntitiesShown           = ['shortname', 'name'];
    protected static array $addEntities                = [['shortname'                => 'nc',
                                                           'name'                     => 'New Contest',
                                                           'activatetimeString'       => '2021-07-17 16:08:00 Europe/Amsterdam',
                                                           'starttimeString'          => '2021-07-17 16:09:00 Europe/Amsterdam',
                                                           'freezetimeString'         => '2021-07-17 16:10:00 Europe/Amsterdam',
                                                           'endtimeString'            => '2021-07-17 16:11:00 Europe/Amsterdam',
                                                           'unfreezetimeString'       => '2021-07-17 16:12:00 Europe/Amsterdam',
                                                           'deactivatetimeString'     => '2021-07-17 16:13:00 Europe/Amsterdam',
                                                           'processBalloons'          => true,
                                                           'medalsEnabled'            => true,
                                                           'enabled'                  => true,
                                                           'runtimeAsScoreTiebreaker' => true,
                                                           'openToAllTeams'           => true,
                                                           'public'                   => true,
                                                           'starttimeEnabled'         => true,
                                                           'goldMedals'               => '1',
                                                           'silverMedals'             => '1',
                                                           'bronzeMedals'             => '1',
                                                           'medalCategories'          => ['0' => 'self-registered']],
                                                          ['shortname'            => 'CLICS_offset_HMM',
                                                           'name'                 => 'No Timezone but only offset',
                                                           'activatetimeString'   => '2021-07-17 16:08:00+1:11',
                                                           'starttimeString'      => '2021-07-17 16:09:00+1:11',
                                                           'freezetimeString'     => '2021-07-17 16:10:00+1:11',
                                                           'endtimeString'        => '2021-07-17 16:11:00+1:11',
                                                           'unfreezetimeString'   => '2021-07-17T16:12:00+1:11',
                                                           'deactivatetimeString' => '2021-07-17T16:13:00+1:11'],
                                                          ['shortname'            => 'CLICS_offset_HHMM',
                                                           'name'                 => 'No Timezone but only offset',
                                                           'activatetimeString'   => '2021-07-17 16:08:00+11:11',
                                                           'starttimeString'      => '2021-07-17 16:09:00+11:11',
                                                           'freezetimeString'     => '2021-07-17 16:10:00+11:11',
                                                           'endtimeString'        => '2021-07-17 16:11:00+11:11',
                                                           'unfreezetimeString'   => '2021-07-17T16:12:00+11:11',
                                                           'deactivatetimeString' => '2021-07-17T16:13:00+11:11'],
                                                          ['shortname'            => 'CLICS_offset_0H00',
                                                           'name'                 => 'No Timezone but only offset',
                                                           'activatetimeString'   => '2021-07-17 16:08:00+01:00',
                                                           'starttimeString'      => '2021-07-17 16:09:00+01:00',
                                                           'freezetimeString'     => '2021-07-17 16:10:00+01:00',
                                                           'endtimeString'        => '2021-07-17 16:11:00+01:00',
                                                           'unfreezetimeString'   => '2021-07-17T16:12:00+01:00',
                                                           'deactivatetimeString' => '2021-07-17T16:13:00+01:00'],
                                                          ['shortname'            => 'CLICS_offset_H',
                                                           'name'                 => 'No Timezone but only offset',
                                                           'activatetimeString'   => '2021-07-17 16:08:00+1',
                                                           'starttimeString'      => '2021-07-17 16:09:00+1',
                                                           'freezetimeString'     => '2021-07-17 16:10:00+1',
                                                           'endtimeString'        => '2021-07-17 16:11:00+1',
                                                           'unfreezetimeString'   => '2021-07-17T16:12:00+1',
                                                           'deactivatetimeString' => '2021-07-17T16:13:00+1'],
                                                          ['shortname'            => 'CLICS_offset_-HHH',
                                                           'name'                 => 'No Timezone but only offset',
                                                           'activatetimeString'   => '2021-07-17 16:08:00-01',
                                                           'starttimeString'      => '2021-07-17 16:09:00-01',
                                                           'freezetimeString'     => '2021-07-17 16:10:00-01',
                                                           'endtimeString'        => '2021-07-17 16:11:00-01',
                                                           'unfreezetimeString'   => '2021-07-17T16:12:00-01',
                                                           'deactivatetimeString' => '2021-07-17T16:13:00-01'],
                                                          ['shortname'            => 'utc_Z',
                                                           'name'                 => 'UTC (Z)',
                                                           'activatetimeString'   => '2021-07-17 16:08:00Z',
                                                           'starttimeString'      => '2021-07-17 16:09:00.0Z',
                                                           'freezetimeString'     => '2021-07-17 16:10:00.00Z',
                                                           'endtimeString'        => '2021-07-17 16:11:00.000Z',
                                                           'unfreezetimeString'   => '2021-07-17T16:12:00.1Z',
                                                           'deactivatetimeString' => '2021-07-17T16:13:00.2Z'],
                                                          ['shortname'            => 'otzcet',
                                                           'name'                 => 'Other timezone (CET)',
                                                           'activatetimeString'   => '2021-07-17 16:08:00 CET',
                                                           'starttimeString'      => '2021-07-17 16:09:00 CET',
                                                           'freezetimeString'     => '2021-07-17 16:10:00 CET',
                                                           'endtimeString'        => '2021-07-17 16:11:00 CET',
                                                           'unfreezetimeString'   => '2021-07-17 16:12:00 CET',
                                                           'deactivatetimeString' => '2021-07-17 16:13:00 CET'],
                                                          ['shortname'            => 'otzAfricaPorto-Novo',
                                                           'name'                 => 'Other timezone (Africa/Porto-Novo)',
                                                           'activatetimeString'   => '2021-07-17 16:08:00 Africa/Porto-Novo',
                                                           'starttimeString'      => '2021-07-17 16:09:00 Africa/Porto-Novo',
                                                           'freezetimeString'     => '2021-07-17 16:10:00 Africa/Porto-Novo',
                                                           'endtimeString'        => '2021-07-17 16:11:00 Africa/Porto-Novo',
                                                           'unfreezetimeString'   => '2021-07-17 16:12:00 Africa/Porto-Novo',
                                                           'deactivatetimeString' => '2021-07-17 16:13:00 Africa/Porto-Novo'],
                                                          ['shortname'            => 'otzunder',
                                                           'name'                 => 'Other timezone (Underscore)',
                                                           'activatetimeString'   => '2021-07-17 16:08:00 America/Porto_Velho',
                                                           'starttimeString'      => '2021-07-17 16:09:00 America/Porto_Velho',
                                                           'freezetimeString'     => '2021-07-17 16:10:00 America/Porto_Velho',
                                                           'endtimeString'        => '2021-07-17 16:11:00 America/Porto_Velho',
                                                           'unfreezetimeString'   => '',
                                                           'deactivatetimeString' => ''],
                                                          ['shortname'            => 'otzGMT',
                                                           'name'                 => 'Other timezone (GMT)',
                                                           'activatetimeString'   => '2021-07-17 16:08:00 Etc/GMT-3',
                                                           'starttimeString'      => '2021-07-17 16:09:00 Etc/GMT-3',
                                                           'freezetimeString'     => '2021-07-17 16:10:00 Etc/GMT-3',
                                                           'endtimeString'        => '2021-07-17 16:11:00 Etc/GMT-3',
                                                           'unfreezetimeString'   => '',
                                                           'deactivatetimeString' => ''],
                                                          ['shortname'            => 'otzGMT2',
                                                           'name'                 => 'Other timezone (GMT)',
                                                           'activatetimeString'   => '2021-07-17 16:08:00 Etc/GMT+3',
                                                           'starttimeString'      => '2021-07-17 16:09:00 Etc/GMT+3',
                                                           'freezetimeString'     => '2021-07-17 16:10:00 Etc/GMT+3',
                                                           'endtimeString'        => '2021-07-17 16:11:00 Etc/GMT+3',
                                                           'unfreezetimeString'   => '',
                                                           'deactivatetimeString' => ''],
                                                          ['shortname'            => 'otzrel',
                                                           'name'                 => 'Other timezone (Relative)',
                                                           'activatetimeString'   => '-10:00',
                                                           'starttimeString'      => '2021-07-17 16:09:00 Atlantic/Reykjavik',
                                                           'freezetimeString'     => '+0:01',
                                                           'endtimeString'        => '+1111:11',
                                                           'unfreezetimeString'   => '',
                                                           'deactivatetimeString' => ''],
                                                          ['shortname'            => 'other_split_char',
                                                           'name'                 => 'Other CLICS splitchar',
                                                           'activatetimeString'   => '-10:00',
                                                           'starttimeString'      => '2021-07-17T16:09:00 Atlantic/Reykjavik',
                                                           'freezetimeString'     => '+0:01',
                                                           'endtimeString'        => '+1111:11',
                                                           'unfreezetimeString'   => '',
                                                           'deactivatetimeString' => ''],
                                                          ['shortname'            => 'nofr',
                                                           'name'                 => 'No Freeze',
                                                           'freezetimeString'     => '',
                                                           'unfreezetimeString'   => ''],
                                                          ['shortname'            => 'dirstart',
                                                           'name'                 => 'Direct start minimal',
                                                           'activatetimeString'   => '2021-07-17 16:08:00 Europe/Amsterdam',
                                                           'starttimeString'      => '2021-07-17 16:08:00 Europe/Amsterdam',
                                                           'freezetimeString'     => '',
                                                           'endtimeString'        => '2021-07-17 16:11:00 Europe/Amsterdam',
                                                           'unfreezetimeString'   => '',
                                                           'deactivatetimeString' => ''],
                                                          ['shortname'            => 'dirfreeze',
                                                           'name'                 => 'Direct freeze minimal',
                                                           'activatetimeString'   => '2021-07-17 16:07:59 Europe/Amsterdam',
                                                           'starttimeString'      => '2021-07-17 16:08:00 Europe/Amsterdam',
                                                           'freezetimeString'     => '2021-07-17 16:08:00 Europe/Amsterdam',
                                                           'endtimeString'        => '2021-07-17 16:11:00 Europe/Amsterdam',
                                                           'unfreezetimeString'   => '2021-07-17 16:11:00 Europe/Amsterdam',
                                                           'deactivatetimeString' => '2021-07-17 16:11:00 Europe/Amsterdam'],
                                                          ['shortname'            => 'dirfreezerel',
                                                           'name'                 => 'Direct freeze minimal relative',
                                                           'activatetimeString'   => '-0:00',
                                                           'starttimeString'      => '2021-07-17 16:08:00 Europe/Amsterdam',
                                                           'freezetimeString'     => '+0:00',
                                                           'endtimeString'        => '+10:00',
                                                           'unfreezetimeString'   => '+25:00',
                                                           'deactivatetimeString' => ''],
                                                          ['shortname'            => 'dirfreezerelnoplus',
                                                           'name'                 => 'Direct freeze minimal relative',
                                                           'activatetimeString'   => '-0:00',
                                                           'starttimeString'      => '2021-07-17 16:08:00 Europe/Amsterdam',
                                                           'freezetimeString'     => '0:00',
                                                           'endtimeString'        => '+10:00',
                                                           'unfreezetimeString'   => '25:00',
                                                           'deactivatetimeString' => ''],
                                                          ['shortname' => 'rel',
                                                           'name' => 'Relative contest',
                                                           'activatetimeString' => '-1:00',
                                                           'starttimeString' => '1990-07-17 16:00:00 America/Noronha',
                                                           'freezetimeString' => '+1:00',
                                                           'endtimeString' => '+1:00:01.13',
                                                           'unfreezetimeString' => '+0005:50:50.123456',
                                                           'deactivatetimeString' => '+9999:50:50.123456'],
                                                          ['shortname' => '.dot.dot.'],
                                                          ['shortname' => '1number1n1'],
                                                          ['shortname' => '_underscore_u_'],
                                                          ['shortname' => '-hyphen-h-'],
                                                          ['shortname' => 'unicode_name',
                                                           'name' => '🕑'],
                                                          ['shortname' => 'printable_ascii.1',
                                                           'name' => '`!#$%&()*+,-./0123456789:;<=>?@A'],
                                                          ['shortname' => 'printable_ascii-2',
                                                           'name' => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'],
                                                          ['shortname' => 'printable_ascii_3',
                                                           'name' => 'abcdefghijklmnopqrstuvwxyz{|}~""'],
                                                          ['shortname' => 'printable_ascii_4',
                                                           'name' => '[]^_`a'],
                                                          ['shortname' => 'printable_ascii_5',
                                                           'name' => "\\''"],
                                                          ['shortname' => 'na',
                                                           'name' => 'No Medals',
                                                           'medalsEnabled' => false,
                                                           'medalCategories' => []],
                                                          ['shortname' => 'na2',
                                                           'name' => 'No Medals 2',
                                                           'medalsEnabled' => false],
                                                          ['shortname' => 'npub',
                                                           'name' => 'Not Public',
                                                           'public' => false],
                                                          ['shortname' => 'dst',
                                                           'name' => 'Disable startTime',
                                                           'starttimeEnabled' => false],
                                                          ['shortname' => 'nbal',
                                                           'name' => 'No balloons',
                                                           'processBalloons' => false],
                                                          ['shortname' => 'dis',
                                                           'name' => 'Disabled',
                                                           'enabled' => false],
                                                          ['shortname' => 'nall',
                                                           'name' => 'Private contest',
                                                           'openToAllTeams' => false],
                                                          ['shortname' => 'runtimeTie',
                                                           'name' => 'Runtime_as*tie',
                                                           'runtimeAsScoreTiebreaker' => true],
                                                          ['shortname' => 'contest_warning',
                                                           'warningMessage' => 'This is not a contest, this is an Unit test'],
                                                          ['shortname' => 'za',
                                                           'name' => 'Zero Medals',
                                                           'goldMedals' => '0',
                                                           'silverMedals' => '0',
                                                           'bronzeMedals' => '0',
                                                           'medalsEnabled' => true,
                                                           'medalCategories' => ['0' => 'self-registered']],
                                                          ['shortname' => 'prob',
                                                           'problems' => ['0' => ['shortname' => 'boolfind',
                                                                                  'points' => '1',
                                                                                  'allowSubmit' => '1',
                                                                                  'allowJudge' => '1',
                                                                                  'color' => '#ffffff',
                                                                                  'lazyEvalResults' => '0',
                                                                                  'problem' => 'fltcmp']]],
                                                          ['shortname' => 'multprob',
                                                           'name' => 'Contest with problems',
                                                           'problems' => ['0' => ['problem' => 'fltcmp',
                                                                                  'shortname' => 'fcmp',
                                                                                  'points' => '2',
                                                                                  'allowSubmit' => '1',
                                                                                  'allowJudge' => '1',
                                                                                  'color' => '#000000',
                                                                                  'lazyEvalResults' => '0'],
                                                                          '1' => ['problem' => 'hello',
                                                                                  'shortname' => 'hw',
                                                                                  'points' => '1',
                                                                                  'allowSubmit' => '0',
                                                                                  'allowJudge' => '1',
                                                                                  'color' => '#000000',
                                                                                  'lazyEvalResults' => '0'],
                                                                          '2' => ['problem' => 'boolfind',
                                                                                  'shortname' => 'p3',
                                                                                  'points' => '1',
                                                                                  'allowSubmit' => '1',
                                                                                  'allowJudge' => '0',
                                                                                  'color' => 'yellow',
                                                                                  'lazyEvalResults' => '1']]],
                                                          ['shortname' => 'singleprobspecialchars',
                                                           'name' => 'Contest shortname with special chars',
                                                           'problems' => ['0' => ['problem' => 'fltcmp',
                                                                                  'shortname' => '!@#$%^&*()chars<>',
                                                                                  'points' => '2',
                                                                                  'allowSubmit' => '1',
                                                                                  'allowJudge' => '1',
                                                                                  'color' => '#000000',
                                                                                  'lazyEvalResults' => '0']]]];
    protected static array $addEntitiesFailure         = ['Contest should not have multiple timezones.' => [['shortname' => 'tz',
                                                                                                             'name' => 'Timezones',
                                                                                                             'activatetimeString' => '1990-07-17 16:00:00 Africa/Douala',
                                                                                                             'starttimeString' => '1990-07-17 16:00:00 Etc/GMT+2',
                                                                                                             'freezetimeString' => '1990-07-17 16:00:00 America/Paramaribo']],
                                                          'This value should not be blank.' => [['shortname' => '', 'name' => 'Empty'],
                                                                                                ['name' => '', 'shortname' => 'empty_name'],
                                                                                                ['problems' => ['0' => ['problem' => '2',
                                                                                                                        'shortname' => '',
                                                                                                                        'points' => '3',
                                                                                                                        'allowSubmit' => '1',
                                                                                                                        'allowJudge' => '1',
                                                                                                                        'color' => '#000000',
                                                                                                                        'lazyEvalResults' => '0']], 'name' => 'Problem shortname empty']],
                                                          'Unknown problem provided' => [['problems' => ['0' => ['problem' => '',
                                                                                                                 'shortname' => 'empty_problem',
                                                                                                                 'points' => '3',
                                                                                                                 'allowSubmit' => '1',
                                                                                                                 'allowJudge' => '1',
                                                                                                                 'color' => '#000000',
                                                                                                                 'lazyEvalResults' => '0']], 'name' => 'No problem provided']],
                                                          'The selected choice is invalid.' => [['problems' => ['0' => ['problem' => '404',
                                                                                                                        'shortname' => 'unknown_problem',
                                                                                                                        'points' => '3',
                                                                                                                        'allowSubmit' => '1',
                                                                                                                        'allowJudge' => '1',
                                                                                                                        'color' => '#000000',
                                                                                                                        'lazyEvalResults' => '0']], 'name' => 'No known problem']],
                                                          'Only letters, numbers, dashes, underscores and dots are allowed.' => [['shortname' => '"quoted"']]];

    protected function helperProvideTranslateAddEntity(array $entity, array $expected): array
    {
        return [$entity, $expected];
    }

    /**
     * @return array{0: UploadedFile, 1: string}
     */
    private static function temporaryProblemsetFile(string $content, string $originalName = 'problemset.txt'): array
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'contest-problemset-');
        self::assertIsString($tempFile);
        self::assertNotFalse(file_put_contents($tempFile, $content));

        return [new UploadedFile($tempFile, $originalName, 'text/plain', null, true), $tempFile];
    }

    /**
     * Submit the normal add-contest form, but inject a file upload for the
     * transient contestProblemsetFile field. The generic add helper does not
     * support file uploads.
     *
     * @param array<string, mixed> $element
     */
    private function submitAddContestFormWithProblemset(array $element, UploadedFile $problemset): void
    {
        self::assertSelectorExists('a:contains(' . $this->addButton . ')');

        $formFields = [];
        foreach ($element as $id => $field) {
            if (is_bool($field) || $id === static::$addPlus) {
                continue;
            }

            $formId = str_replace('.', '][', $id);
            $formFields[static::$addForm . $formId . ']'] = $field;
        }

        $this->verifyPageResponse('GET', static::$baseUrl . static::$add, 200);

        $button = $this->client->getCrawler()->selectButton('Save');
        $form = $button->form($formFields, 'POST');
        $formName = str_replace('[', '', static::$addForm);

        foreach ($element as $id => $field) {
            if (!is_bool($field)) {
                continue;
            }

            if ($field) {
                $form[$formName][$id]->tick();
            } else {
                $form[$formName][$id]->untick();
            }
        }

        $rawValues = $form->getPhpValues();
        if (static::$addPlus !== null && array_key_exists(static::$addPlus, $element)) {
            $rawValues[$formName][static::$addPlus] = $element[static::$addPlus];
        }

        $rawFiles = $form->getPhpFiles();
        $rawFiles[$formName] ??= [];
        $rawFiles[$formName]['contestProblemsetFile'] = $problemset;

        $this->client->request($form->getMethod(), $form->getUri(), $rawValues, $rawFiles);
    }

    public function testAddContestWithProblemsetDocument(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();

        $shortname = 'psdoc';
        $problemsetContent = "problemset created with contest\n";
        [$problemset, $tempFile] = self::temporaryProblemsetFile($problemsetContent);

        try {
            $element = static::$addEntities[0];
            $element['shortname'] = $shortname;
            $element['name'] = 'Contest with problemset';

            $this->verifyPageResponse('GET', static::$baseUrl, 200);
            $this->submitAddContestFormWithProblemset($element, $problemset);

            self::assertNotSame(
                500,
                $this->client->getResponse()->getStatusCode(),
                $this->client->getResponse()->getContent() ?: ''
            );
            self::assertTrue(
                $this->client->getResponse()->isRedirect(),
                $this->client->getResponse()->getContent() ?: ''
            );
            $this->client->followRedirect();
            self::assertTrue(
                $this->client->getResponse()->isSuccessful(),
                $this->client->getResponse()->getContent() ?: ''
            );
        } finally {
            @unlink($tempFile);
        }

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => $shortname]);
        self::assertInstanceOf(Contest::class, $contest);
        self::assertSame('txt', $contest->getContestProblemsetType());

        /** @var ContestProblemsetContent[] $contents */
        $contents = $em->getRepository(ContestProblemsetContent::class)
            ->findBy(['contest' => $contest]);

        self::assertCount(1, $contents);
        self::assertSame($problemsetContent, $contents[0]->getContent());
        self::assertSame($contest->getCid(), $contents[0]->getContest()->getCid());
    }

    public function testEditContestProblemsetReplacement(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        self::assertInstanceOf(Contest::class, $contest);
        $oldContent = (new ContestProblemsetContent())
            ->setContest($contest)
            ->setContent("old problemset document\n");
        $contest
            ->setContestProblemsetContent($oldContent)
            ->setContestProblemsetType('txt');
        $em->persist($oldContent);
        $em->flush();
        $em->clear();

        $replacementContent = "replacement problemset document\n";
        [$replacement, $tempFile] = self::temporaryProblemsetFile($replacementContent);
        try {
            $this->verifyPageResponse('GET', '/jury/contests/demo/edit', 200);
            $form = $this->getCurrentCrawler()->selectButton('Save')->form();
            $formName = str_replace('[', '', static::$addForm);
            $rawValues = $form->getPhpValues();
            $rawFiles = $form->getPhpFiles();
            $rawFiles[$formName] ??= [];
            $rawFiles[$formName]['contestProblemsetFile'] = $replacement;

            $this->client->request($form->getMethod(), $form->getUri(), $rawValues, $rawFiles);
            self::assertTrue(
                $this->client->getResponse()->isRedirect(),
                $this->client->getResponse()->getContent() ?: ''
            );
        } finally {
            @unlink($tempFile);
        }

        $em->clear();
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        self::assertInstanceOf(Contest::class, $contest);
        self::assertSame('txt', $contest->getContestProblemsetType());

        /** @var ContestProblemsetContent[] $contents */
        $contents = $em->getRepository(ContestProblemsetContent::class)
            ->findBy(['contest' => $contest]);
        self::assertCount(1, $contents);
        self::assertSame($replacementContent, $contents[0]->getContent());
    }

    public function testEditContestProblemsetDeleteCheckbox(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $problemsetContent = "problemset to keep, then delete\n";
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        self::assertInstanceOf(Contest::class, $contest);

        $content = (new ContestProblemsetContent())
            ->setContest($contest)
            ->setContent($problemsetContent);
        $contest
            ->setContestProblemsetContent($content)
            ->setContestProblemsetType('txt');
        $em->persist($content);
        $em->flush();
        $em->clear();

        $contestId = 'demo';
        $this->verifyPageResponse('GET', "/jury/contests/$contestId/edit", 200);

        self::assertSelectorExists('#contest_clearContestProblemset:not([disabled])');
        self::assertSelectorExists('label[for="contest_clearContestProblemset"]');
        self::assertSelectorExists('a[target="_blank"][href$="/problemset"]');

        $crawler = $this->getCurrentCrawler();
        $form = $crawler->selectButton('Save')->form();
        $this->client->submit($form);

        self::assertTrue(
            $this->client->getResponse()->isRedirect(),
            $this->client->getResponse()->getContent() ?: ''
        );

        $em->clear();
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        self::assertInstanceOf(Contest::class, $contest);
        self::assertSame($problemsetContent, $contest->getContestProblemset());
        self::assertSame('txt', $contest->getContestProblemsetType());

        $this->verifyPageResponse('GET', "/jury/contests/$contestId/edit", 200);
        $crawler = $this->getCurrentCrawler();
        $form = $crawler->selectButton('Save')->form();
        $formName = str_replace('[', '', static::$addForm);
        $form[$formName]['clearContestProblemset']->tick();
        $this->client->submit($form);

        self::assertTrue(
            $this->client->getResponse()->isRedirect(),
            $this->client->getResponse()->getContent() ?: ''
        );

        $em->clear();
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        self::assertInstanceOf(Contest::class, $contest);
        self::assertNull($contest->getContestProblemsetContent());
        self::assertNull($contest->getContestProblemsetType());

        $contents = $em->getRepository(ContestProblemsetContent::class)
            ->findBy(['contest' => $contest]);
        self::assertCount(0, $contents);
    }

    public function testUnlockJudgeTasks(): void
    {
        // First, check that adding a submission creates a queue task and 4 judge tasks.
        $this->addSubmission('DOMjudge', 'fltcmp');
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $queueTaskQuery = $em->createQueryBuilder()
            ->from(QueueTask::class, 'qt')
            ->select('COUNT(qt)')
            ->getQuery();
        $judgeTaskQuery = $em->createQueryBuilder()
            ->from(JudgeTask::class, 'jt')
            ->select('COUNT(jt)')
            ->getQuery();

        self::assertEquals(1, $queueTaskQuery->getSingleScalarResult());
        self::assertEquals(4, $judgeTaskQuery->getSingleScalarResult());

        // Now, disable the problem.
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $contestId = $contest->getExternalid();
        $url = "/jury/contests/$contestId/edit";
        $this->verifyPageResponse('GET', $url, 200);

        $crawler = $this->getCurrentCrawler();
        $form = $crawler->filter('form')->form();
        $formData = $form->getPhpValues();
        $problemIndex = null;
        foreach ($formData['contest']['problems'] as $index => $problem) {
            if (($problem['shortname'] ?? null) === 'B') {
                $problemIndex = $index;
                unset($formData['contest']['problems'][$index]['allowJudge']);
            }
        }

        $this->client->request($form->getMethod(), $form->getUri(), $formData, $form->getPhpFiles());

        // Submit again.
        $this->addSubmission('DOMjudge', 'fltcmp');

        // This should not add more queue or judge tasks.
        self::assertEquals(1, $queueTaskQuery->getSingleScalarResult());
        self::assertEquals(4, $judgeTaskQuery->getSingleScalarResult());

        // Enable judging again.
        $formData['contest']['problems'][$problemIndex]['allowJudge'] = '1';
        $this->client->request($form->getMethod(), $form->getUri(), $formData, $form->getPhpFiles());

        // This should add more queue and judge tasks.
        self::assertEquals(2, $queueTaskQuery->getSingleScalarResult());
        self::assertEquals(8, $judgeTaskQuery->getSingleScalarResult());
    }

    public function testCheckAddMultipleTimezonesAdmin(): void
    {
        $input = ['shortname' => 'tz',
                  'name' => 'Timezones',
                  'activatetimeString' => '1990-07-17 16:00:00 Africa/Douala',
                  'starttimeString' => '1990-07-17 16:00:00 Etc/GMT+2',
                  'freezetimeString' => '1990-07-17 16:00:00 America/Paramaribo'];
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();
        $this->verifyPageResponse('GET', static::$baseUrl, 200);
        if (static::$add !== '') {
            self::assertSelectorExists('a:contains(' . $this->addButton . ')');
            $formFields = [];
            // First fill with default values, the 0th item of the array
            // Overwrite with data to test with.
            foreach ([static::$addEntities[0], $input] as $item) {
                foreach ($item as $id => $field) {
                    // Skip elements which we cannot set yet.
                    // We can not set checkboxes directly.
                    // We can not set the fields set by JS directly.
                    if (is_bool($field) || $id === static::$addPlus) {
                        continue;
                    }
                    $formId = str_replace('.', '][', $id);
                    $formFields[static::$addForm . $formId . "]"] = $field;
                }
            }
            $this->verifyPageResponse('GET', static::$baseUrl . static::$add, 200);
            $button = $this->client->getCrawler()->selectButton('Save');
            $form = $button->form($formFields, 'POST');
            $formName = str_replace('[', '', static::$addForm);
            // Get the underlying object to inject elements not currently in the DOM.
            $rawValues = $form->getPhpValues();
            foreach ([static::$addEntities[0], $input] as $item) {
                if (key_exists(static::$addPlus, $item)) {
                    $rawValues[$formName . static::$addPlus . ']'] = $item[static::$addPlus];
                }
            }
            // Set checkboxes
            foreach ([static::$addEntities[0], $input] as $item) {
                foreach ($item as $id => $field) {
                    if (!is_bool($field)) {
                        continue;
                    }
                    if ($field) {
                        $form[$formName][$id]->tick();
                    } else {
                        $form[$formName][$id]->untick();
                    }
                }
            }
            $this->client->submit($form);
            self::assertSelectorExists('body:contains("Contest should not have multiple timezones.")');
        }
    }

    public function testLockedContest(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $contest->setIsLocked(false);
        $contestId = $contest->getExternalid();
        $editUrl = "/jury/contests/$contestId/edit";
        $deleteUrl = "/jury/contests/$contestId/delete";
        $contestUrl = "/jury/contests/$contestId";
        $em->flush();

        // Contest is unlocked, so we should be able to edit.
        $this->verifyPageResponse('GET', $editUrl, 200);

        // We should see all normal buttons including a lock button.
        $this->verifyPageResponse('GET', $contestUrl, 200);
        $crawler = $this->getCurrentCrawler();
        $titles = $crawler->filter('div.button-row a[title], div.button-row button[title]')->each(
            fn(Crawler $node, $i) => $node->attr('title')
        );
        $expectedTitles = [
            'Edit',
            'Delete',
            'Lock',
            'Judge remaining testcases',
            'Heat up judgehosts with contest data',
        ];
        self::assertTrue(array_intersect($titles, $expectedTitles) == $expectedTitles);

        // The requests share the entity manager, so don't reuse what they loaded.
        $em->clear();
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $contest->setIsLocked(true);
        $em->flush();

        // Contest is locked, so we should not be able to edit.
        $this->verifyPageResponse('GET', $editUrl, 302, $contestUrl);

        // We should not see buttons that modify state, but see the normal buttons.
        $this->verifyPageResponse('GET', $contestUrl, 200);
        $crawler = $this->getCurrentCrawler();
        $titles = $crawler->filter('div.button-row a[title], div.button-row button[title]')->each(
            fn(Crawler $node, $i) => $node->attr('title')
        );
        $expectedTitles = [
            'Unlock',
            'Judge remaining testcases',
            'Heat up judgehosts with contest data',
        ];
        self::assertTrue(array_intersect($titles, $expectedTitles) == $expectedTitles);
        $unexpectedTitles = [
            'Finalize this contest',
            'Edit',
            'Delete',
            'Lock',
        ];
        self::assertTrue(array_intersect($titles, $unexpectedTitles) == []);

        // Deleting a locked contest does not work.
        $this->verifyPageResponse('GET', $deleteUrl, 302, $contestUrl);

        // Deleting an unlocked contest works.
        $em->clear();
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        $contest->setIsLocked(false);
        $em->flush();
        $this->verifyPageResponse('GET', $deleteUrl, 200);
        $crawler = $this->getCurrentCrawler();
        self::assertStringStartsWith('Delete contest ', $crawler->filter('h1')->text());
    }

    public function testFinalizeBlockerShowsUnjudgedSubmissionExternalId(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();
        $this->loadFixture(UnjudgedSubmissionFixture::class);

        $this->verifyPageResponse('GET', '/jury/contests/demo/finalize', 200);
        $blockers = $this->getCurrentCrawler()
            ->filter('.alert-danger li')
            ->each(fn(Crawler $node) => $node->text());

        $unjudgedBlockers = array_values(array_filter(
            $blockers,
            fn(string $blocker) => str_starts_with($blocker, 'Unjudged submissions found:')
        ));
        self::assertCount(1, $unjudgedBlockers, implode("\n", $blockers));
        self::assertSame(
            'Unjudged submissions found: ' . UnjudgedSubmissionFixture::EXTERNAL_ID,
            $unjudgedBlockers[0]
        );
    }

    public function testDeleteContestWithSubmissionsAndRuns(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();

        // 1. Populate submissions and runs across multiple teams/problems in 'demo' contest
        $this->loadFixture(PreviousSubmissionTestcaseRunsFixture::class);
        $this->addSubmission('DOMjudge', 'fltcmp', 'demo');

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        self::assertNotNull($contest);
        $contest->setIsLocked(false);
        $em->flush();
        $contestId = $contest->getExternalid();

        // 2. Request delete page and submit
        $this->verifyPageResponse('GET', "/jury/contests/$contestId/delete", 200);
        $this->client->submitForm('Delete', []);

        // 3. Follow redirect and assert successful cascade removal
        $this->checkStatusAndFollowRedirect();
        $this->verifyPageResponse('GET', static::$baseUrl, 200);
        self::assertSelectorNotExists('body:contains("Demo contest")');
        self::assertNull($em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']));
    }

    public function testChangingRuntimeTiebreakerRefreshesRankCache(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();
        $this->loadFixture(SampleSubmissionsThreeTriesCorrectFixture::class);

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        /** @var ScoreboardService $scoreboardService */
        $scoreboardService = static::getContainer()->get(ScoreboardService::class);

        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        self::assertNotNull($contest);
        $contest->setIsLocked(false);
        $em->flush();

        $scoreboardService->refreshCache($contest);

        $team = $em->getRepository(Team::class)->findOneBy(['name' => 'Example teamname']);
        self::assertNotNull($team);
        $cid = $contest->getCid();
        $contestId = $contest->getExternalid();
        $teamId = $team->getTeamid();
        $em->clear();

        $fetchSortKey = static fn(): string => (string)$em->getConnection()->fetchOne(
            'SELECT sort_key_restricted FROM rankcache WHERE cid = :cid AND teamid = :teamid',
            ['cid' => $cid, 'teamid' => $teamId]
        );

        // Initially runtime tiebreaker is disabled: 3-element ICPC sort key.
        $initialSortKey = $fetchSortKey();
        self::assertSame(ScoreboardService::getICPCScoreKey(1, 40, 0), $initialSortKey);

        // 1. Enable runtime tiebreaker via the contest detail toggle action.
        $this->client->request('POST', "/jury/contests/$contestId/toggle/tiebreaker", ['value' => '1']);
        $this->checkStatusAndFollowRedirect();
        self::assertSame(ScoreboardService::getRuntimeScoreKey(1, 0), $fetchSortKey());

        // 2. Disable runtime tiebreaker via the contest edit form.
        $this->verifyPageResponse('GET', "/jury/contests/$contestId/edit", 200);
        $form = $this->getCurrentCrawler()->selectButton('Save')->form();
        $tiebreakerField = $form['contest[runtimeAsScoreTiebreaker]'];
        self::assertInstanceOf(ChoiceFormField::class, $tiebreakerField);
        $tiebreakerField->untick();
        $this->client->submit($form);
        $this->checkStatusAndFollowRedirect();
        self::assertSame($initialSortKey, $fetchSortKey());
    }

    public function testChangingAtcoderSettingsRefreshesRankCache(): void
    {
        $this->roles = ['admin'];
        $this->logOut();
        $this->logIn();
        $this->loadFixture(SampleSubmissionsThreeTriesCorrectFixture::class);

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        /** @var ScoreboardService $scoreboardService */
        $scoreboardService = static::getContainer()->get(ScoreboardService::class);

        $contest = $em->getRepository(Contest::class)->findOneBy(['shortname' => 'demo']);
        self::assertNotNull($contest);
        $contest->setIsLocked(false);
        $em->flush();
        $scoreboardService->refreshCache($contest);

        $team = $em->getRepository(Team::class)->findOneBy(['name' => 'Example teamname']);
        self::assertNotNull($team);
        $cid = $contest->getCid();
        $contestId = $contest->getExternalid();
        $teamId = $team->getTeamid();
        $teamPenalty = $team->getPenalty();
        $initialPenaltyTime = $contest->getPenaltyTime();
        $fetchSortKey = static fn(): string => (string)$em->getConnection()->fetchOne(
            'SELECT sort_key_restricted FROM rankcache WHERE cid = :cid AND teamid = :teamid',
            ['cid' => $cid, 'teamid' => $teamId]
        );
        $scoreCacheCells = $em->getConnection()->fetchAllAssociative(
            'SELECT cp.points, sc.submissions_restricted, sc.solvetime_restricted
             FROM scorecache sc
             JOIN contestproblem cp ON cp.cid = sc.cid AND cp.probid = sc.probid
             WHERE sc.cid = :cid AND sc.teamid = :teamid AND sc.is_correct_restricted = 1',
            ['cid' => $cid, 'teamid' => $teamId]
        );
        self::assertNotEmpty($scoreCacheCells);
        self::assertGreaterThan(
            1,
            array_sum(array_map(static fn(array $cell): int => (int)$cell['submissions_restricted'], $scoreCacheCells))
        );

        $atCoderKey = static function (int $penaltyTime) use ($scoreCacheCells, $teamPenalty): string {
            $numPoints = 0;
            $latestCorrectTime = 0;
            $wrongPenalty = 0;
            foreach ($scoreCacheCells as $cell) {
                $numPoints += (int)$cell['points'];
                $latestCorrectTime = max($latestCorrectTime, (int)floor((float)$cell['solvetime_restricted'] / 60));
                $wrongPenalty += ((int)$cell['submissions_restricted'] - 1) * $penaltyTime;
            }
            return ScoreboardService::getAtCoderScoreKey(
                $numPoints,
                $teamPenalty + $latestCorrectTime + $wrongPenalty
            );
        };

        $this->verifyPageResponse('GET', "/jury/contests/$contestId/edit", 200);
        $form = $this->getCurrentCrawler()->selectButton('Save')->form();
        $scoreboardTypeField = $form['contest[scoreboardType]'];
        self::assertInstanceOf(ChoiceFormField::class, $scoreboardTypeField);
        $scoreboardTypeField->select(ScoreboardType::ATCODER->value);
        $this->client->submit($form);
        $this->checkStatusAndFollowRedirect();
        self::assertSame($atCoderKey($initialPenaltyTime), $fetchSortKey());

        $this->verifyPageResponse('GET', "/jury/contests/$contestId/edit", 200);
        $form = $this->getCurrentCrawler()->selectButton('Save')->form();
        $form['contest[penaltyTime]']->setValue('5');
        $this->client->submit($form);
        $this->checkStatusAndFollowRedirect();
        self::assertSame($atCoderKey(5), $fetchSortKey());
    }
}
