<?php declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Entity\Contest;
use App\Entity\ContestProblem;
use App\Entity\ExternalSourceWarning;
use App\Entity\Testcase as TestcaseEntity;
use App\Service\AwardService;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use App\Service\EventLogService;
use App\Service\SubmissionService;
use App\Twig\TwigExtension;
use App\Utils\Utils;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Filters marked `isSafe: ['html']` are put into the page as raw markup, so each has to escape
 * whatever it interpolates itself. The ones covered here render values we do not control:
 * testcase descriptions and filenames from imported problem archives, and warnings and
 * external ids the shadow importer writes straight from the remote CCS.
 *
 * `AppAssert\Identifier` looks like it makes those external ids safe, but it only applies when
 * the validator runs and `ExternalContestSourceService` never runs it.
 *
 * Not covered here, because they interpolate nothing we do not already constrain: `button` is
 * called with literals from our own templates, `codeEditor` with a language id that only an
 * admin can set through a validated form, and `countryFlag` with a code that has been resolved
 * against the ICU country list by the time it is used.
 */
class TwigExtensionTest extends TestCase
{
    /**
     * A payload that renders harmlessly as text but executes if it reaches the page as markup.
     */
    private const XSS_PAYLOAD = '<img src=x onerror="alert(1)">';

    private TwigExtension $twigExtension;
    private DOMJudgeService&MockObject $dj;
    private ConfigurationService&MockObject $config;
    private RouterInterface&MockObject $router;
    private SerializerInterface&MockObject $serializer;
    private Environment&MockObject $twigEnvironment;

    protected function setUp(): void
    {
        $this->dj         = $this->createMock(DOMJudgeService::class);
        $this->config     = $this->createMock(ConfigurationService::class);
        $this->router     = $this->createMock(RouterInterface::class);
        $this->serializer = $this->createMock(SerializerInterface::class);

        $this->twigEnvironment = $this->createMock(Environment::class);
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'));
        $this->twigEnvironment->method('render')->willReturnCallback($twig->render(...));
        $this->twigExtension = new TwigExtension(
            $this->dj,
            $this->config,
            $this->twigEnvironment,
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(SubmissionService::class),
            $this->createMock(EventLogService::class),
            $this->createMock(AwardService::class),
            $this->createMock(TokenStorageInterface::class),
            $this->createMock(AuthorizationCheckerInterface::class),
            $this->router,
            $this->serializer,
            '/tmp'
        );
    }



    public function testCustomAssetFilesOnlyAsksForFilesOfItsOwnType(): void
    {
        $this->dj->expects(self::once())
            ->method('getAssetFiles')
            ->with('js/custom', ['js'])
            ->willReturn(['a.js', 'b.js']);

        self::assertSame(['a.js', 'b.js'], $this->twigExtension->customAssetFiles('js'));
    }

    public function testPrintMetadataNull(): void
    {
        self::assertSame('', $this->twigExtension->printMetadata(null));
    }

    public function testPrintMetadataValid(): void
    {
        $metadata = "cpu-time: 0.123\nwall-time: 0.456\nmemory-bytes: 1048576\nexitcode: 0\nsignal: 0";
        $html = $this->twigExtension->printMetadata($metadata);

        self::assertStringContainsString('0.123s CPU', $html);
        self::assertStringContainsString('0.456s wall', $html);
        self::assertStringContainsString('1 MB', $html);
        self::assertStringContainsString('exit-code: 0', $html);
        self::assertStringContainsString('signal: 0', $html);
    }

    public function testPrintMetadataEscapesHtmlPayload(): void
    {
        $payload  = self::XSS_PAYLOAD;
        $metadata = "cpu-time: {$payload}\nwall-time: {$payload}\nexitcode: {$payload}\nsignal: {$payload}";
        $html     = $this->twigExtension->printMetadata($metadata);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $html);
    }

    /**
     * @param string[] $expectedRows
     */
    #[DataProvider('provideRunDiff')]
    public function testRunDiff(string $team, string $reference, array $expectedRows): void
    {
        $html = $this->twigExtension->runDiff([
            'output_run'       => $team,
            'output_reference' => $reference,
        ]);

        self::assertSame($expectedRows, self::diffRows($html));
    }

    public static function provideRunDiff(): Generator
    {
        // Lines the reference output does not have are shown as removed, and the other way
        // around: a differing number of lines is a difference and must be visible.
        yield 'team has extra lines' => ["1\n2\n3", "1", [
            '1: 1',
            '2: <del>2</del> <ins></ins>',
            '3: <del>3</del> <ins></ins>',
        ]];
        yield 'team misses lines' => ["1", "1\n2\n3", [
            '1: 1',
            '2: <del></del> <ins>2</ins>',
            '3: <del></del> <ins>3</ins>',
        ]];

        // Without a difference to center the window on, show everything rather than a table
        // holding nothing but "[...]" markers.
        $tenLines = implode("\n", range(1, 10));
        yield 'identical outputs' => [$tenLines, $tenLines, [
            '1: 1', '2: 2', '3: 3', '4: 4', '5: 5',
            '6: 6', '7: 7', '8: 8', '9: 9', '10: 10',
        ]];

        // A difference in the middle keeps five lines of context on either side.
        $twentyLines = implode("\n", range(1, 20));
        yield 'difference in the middle' => [
            str_replace("\n7\n", "\nWRONG\n", $twentyLines),
            $twentyLines,
            [
                '[...]: ',
                '2: 2', '3: 3', '4: 4', '5: 5', '6: 6',
                '7: <del>WRONG</del> <ins>7</ins>',
                '8: 8', '9: 9', '10: 10', '11: 11', '12: 12',
                '[...]: ',
            ],
        ];
    }

    /**
     * Reduce a rendered diff table to one "linenr: content" entry per row.
     *
     * @return string[]
     */
    private static function diffRows(string $html): array
    {
        preg_match_all(
            '~<tr><td class="linenr">(.*?)</td><td>(.*?)</td></tr>~s',
            $html, $matches, PREG_SET_ORDER
        );

        return array_map(fn(array $match): string => $match[1] . ': ' . trim($match[2]), $matches);
    }

    /**
     * @param string[] $expectedRows
     */
    #[DataProvider('provideInteractiveLog')]
    public function testInteractiveLog(string $log, bool $forTeam, array $expectedRows): void
    {
        $html = $this->twigExtension->interactiveLog($log, forTeam: $forTeam);

        self::assertSame($expectedRows, self::interactiveLogRows($html));
    }

    public static function provideInteractiveLog(): Generator
    {
        // A message as runpipe writes it: header, direction character, ": ", the message
        // itself and a newline. The header records the size of the message only.
        $message = static fn(string $time, string $message, string $direction): string
            => sprintf("[%s/%d]%s: %s\n", $time, strlen($message), $direction, $message);
        // An EOF marker is only a header and a direction character, with no message at all.
        $eof = static fn(string $time, string $direction): string
            => sprintf("[%s/0]%s", $time, $direction);

        yield 'normal exchange' => [
            'log'          => $message('  0.001s', "5\n", '>') . $message('  0.002s', "7\n", '<')
                                  . $message('  0.123s', "ok\n", '>'),
            'forTeam'      => false,
            'expectedRows' => [
                "  0.001s | 5\u{21B5}<br/> | ",
                "  0.002s |  | 7\u{21B5}<br/>",
                "  0.123s | ok\u{21B5}<br/> | ",
            ],
        ];

        // An EOF marker is shorter than a message with an empty body, so skipping it as if it
        // were one ate the first characters of the next header, mangling its timestamp.
        yield 'EOF marker in the middle' => [
            'log'          => $message('  0.001s', "5\n", '>') . $eof('  0.002s', ']')
                                  . $message('  0.003s', "9\n", '<'),
            'forTeam'      => false,
            'expectedRows' => [
                "  0.001s | 5\u{21B5}<br/> | ",
                '  0.002s | EOF from program | ',
                "  0.003s |  | 9\u{21B5}<br/>",
            ],
        ];

        // "0" is a perfectly fine message, but it is falsy: it used to end the whole table.
        yield 'message of a single zero byte' => [
            'log'          => $message('  0.001s', '0', '<') . $message('  0.002s', "done\n", '>'),
            'forTeam'      => false,
            'expectedRows' => [
                '  0.001s |  | 0',
                "  0.002s | done\u{21B5}<br/> | ",
            ],
        ];

        // A log cut off mid-message still shows what is left of it.
        yield 'log cut off mid-message' => [
            'log'          => $message('  0.001s', "5\n", '>') . '[  0.002s/10]<: trunc',
            'forTeam'      => false,
            'expectedRows' => [
                "  0.001s | 5\u{21B5}<br/> | ",
                '  0.002s |  | trunc',
            ],
        ];

        // Teams do not get the timing column.
        yield 'for team' => [
            'log'          => $message('  0.001s', "5\n", '>') . $message('  0.002s', "7\n", '<'),
            'forTeam'      => true,
            'expectedRows' => [
                "5\u{21B5}<br/> | ",
                " | 7\u{21B5}<br/>",
            ],
        ];
    }

    /**
     * Reduce the rendered log table to one entry per row, cells separated by " | ".
     *
     * @return string[]
     */
    private static function interactiveLogRows(string $html): array
    {
        preg_match_all('~<tr>((?:<td.*?</td>)+)</tr>~s', $html, $matches);

        return array_map(static function (string $row): string {
            preg_match_all('~<td[^>]*>(.*?)</td>~s', $row, $cells);
            return implode(' | ', $cells[1]);
        }, $matches[1]);
    }

    /**
     * @param string[] $hostnames
     */
    #[DataProvider('providePrintHosts')]
    public function testPrintHosts(array $hostnames, string $expected): void
    {
        self::assertSame($expected, strip_tags($this->twigExtension->printHosts($hostnames)));
    }

    public static function providePrintHosts(): Generator
    {
        yield 'no hosts' => [[], ''];
        yield 'single host is shortened' => [['judgehost-1.example.com'], 'judgehost-1'];

        // The common prefix and suffix are factored out, the rest is sorted naturally.
        yield 'common prefix' => [['judgehost-1', 'judgehost-2', 'judgehost-10'], 'judgehost-{1,2,10}'];
        yield 'common suffix' => [['a-judgehost', 'b-judgehost'], '{a,b}-judgehost'];
        yield 'both' => [['judge-1-host', 'judge-2-host'], 'judge-{1,2}-host'];

        // Nothing in common: list the names in full.
        yield 'nothing in common' => [['foo', 'bar'], 'foo, bar'];

        // Hosts in different domains share their first label: only one name is left after
        // shortening, so it must be printed once instead of as "judgehost{,}judgehost".
        yield 'same label, other domain' => [
            ['judgehost.example.com', 'judgehost.example.org'],
            'judgehost',
        ];
        yield 'duplicate hostnames' => [['judgehost-1', 'judgehost-1'], 'judgehost-1'];

        // The common prefix and suffix would overlap: the suffix is clipped so that no part
        // of a hostname is printed twice, and "abab" is still recoverable from the output.
        yield 'overlapping prefix and suffix' => [['abab', 'ab'], 'ab{,ab}'];

        // IP addresses are not shortened.
        yield 'ip addresses' => [['127.0.0.1', '127.0.0.2'], '127.0.0.{1,2}'];
    }

    /**
     * The LaTeX of a document must come back in the order it was taken out of it.
     */
    public function testDomjudgeMarkdownToHtmlRestoresLatex(): void
    {
        $this->useMarkdownRuntime(static fn(string $markdown): string => "<p>$markdown</p>");

        self::assertSame(
            '<p>Let $a^2$ and $b^2$ be squares.</p>',
            $this->twigExtension->domjudgeMarkdownToHTML('Let $a^2$ and $b^2$ be squares.')
        );
    }

    /**
     * A conversion that drops a placeholder leaves its LaTeX unused. That must not end up in
     * the next document: a single page renders many clarifications through this filter.
     */
    public function testDomjudgeMarkdownToHtmlDoesNotLeakLatexBetweenDocuments(): void
    {
        $call = 0;
        // The first conversion drops the placeholder, the second one keeps it.
        $this->useMarkdownRuntime(static function (string $markdown) use (&$call): string {
            return ++$call === 1 ? '' : "<p>$markdown</p>";
        });

        self::assertSame('', $this->twigExtension->domjudgeMarkdownToHTML('Dropped: $a^2$'));
        self::assertSame(
            '<p>Kept: $b^2$</p>',
            $this->twigExtension->domjudgeMarkdownToHTML('Kept: $b^2$')
        );
    }

    /**
     * A conversion can also repeat a placeholder, asking for more LaTeX than was taken out of
     * the document: a link reference definition referenced twice renders its title on both
     * links. There is nothing left to restore for the repeats, which must not be fatal.
     */
    public function testDomjudgeMarkdownToHtmlSurvivesARepeatedPlaceholder(): void
    {
        $this->useMarkdownRuntime(static fn(string $markdown): string => "<p>$markdown|$markdown</p>");

        self::assertSame(
            '<p>Cost $5$|Cost </p>',
            $this->twigExtension->domjudgeMarkdownToHTML('Cost $5$')
        );
    }

    /**
     * Let the markdown filter convert its input with the given callable.
     *
     * @param callable(string): string $convert
     */
    private function useMarkdownRuntime(callable $convert): void
    {
        $runtime = new class ($convert(...)) {
            public function __construct(private readonly Closure $convert) {}

            public function convert(string $body): string
            {
                return ($this->convert)($body);
            }
        };

        $this->twigEnvironment->method('getRuntime')->willReturn($runtime);
    }

    /**
     * Every notation Utils::convertToHex() accepts must render, including the
     * one and three digits per channel forms.
     */
    #[DataProvider('provideHexColorToRGBA')]
    public function testHexColorToRGBA(string $color, float $opacity, string $expected): void
    {
        self::assertSame($expected, $this->twigExtension->hexColorToRGBA($color, $opacity));
    }

    public static function provideHexColorToRGBA(): Generator
    {
        // The same colour in one, two and three hex digits per channel.
        yield ['#abc', 1, 'rgba(170,187,204,1)'];
        yield ['#aabbcc', 1, 'rgba(170,187,204,1)'];
        yield ['#aaabbbccc', 1, 'rgba(170,187,204,1)'];

        // The opacity is the caller's to decide, the colour carries none.
        yield ['#aabbcc', 0, 'rgba(170,187,204,0)'];
        yield ['#aabbcc', 0.5, 'rgba(170,187,204,0.5)'];

        // Colour names go through the same path.
        yield ['firebrick', 1, 'rgba(178,34,34,1)'];

        // Anything convertToHex() rejects is passed through untouched.
        yield ['doesnotexist', 1, 'doesnotexist'];
        yield ['#aabbccdd', 1, '#aabbccdd'];
    }
    public function testDescriptionExpandNull(): void
    {
        self::assertSame('', $this->twigExtension->descriptionExpand(null));
    }

    public function testDescriptionExpandTurnsNewlinesIntoLineBreaks(): void
    {
        self::assertSame(
            'first<br>second<br>third',
            $this->twigExtension->descriptionExpand("first\nsecond\nthird")
        );
    }

    /**
     * Testcase and run descriptions come out of imported problem archives, so a short
     * description must not be able to smuggle markup into the jury interface.
     */
    public function testDescriptionExpandEscapesShortDescription(): void
    {
        $html = $this->twigExtension->descriptionExpand(self::XSS_PAYLOAD);

        self::assertStringNotContainsString('<img', $html);
        self::assertSame('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $html);
    }

    /**
     * Descriptions longer than three lines are collapsed. The visible part is written into
     * the document directly and both parts are stashed in data-attributes that
     * toggleExpand() assigns to innerHTML, so all three places need escaping.
     */
    public function testDescriptionExpandEscapesLongDescription(): void
    {
        $description = implode("\n", [self::XSS_PAYLOAD, 'two', 'three', 'four']);
        $html        = $this->twigExtension->descriptionExpand($description);

        self::assertStringNotContainsString('<img', $html);

        // The collapsed part shows the first three lines, the expanded part shows all four.
        self::assertMatchesRegularExpression('/data-collapsed="[^"]*two&lt;br&gt;three"/', $html);
        self::assertMatchesRegularExpression('/data-expanded="[^"]*three&lt;br&gt;four"/', $html);

        // The data-attributes end up as innerHTML, so they carry the payload escaped twice:
        // once so it survives as attribute text and once so innerHTML renders it as text.
        self::assertStringContainsString('&amp;lt;img src=x onerror=&amp;quot;alert(1)&amp;quot;&amp;gt;', $html);
    }

    public function testDescriptionExpandKeepsLongDescriptionReadable(): void
    {
        $html = $this->twigExtension->descriptionExpand("one\ntwo\nthree\nfour");

        self::assertStringContainsString('one<br>two<br>three', $html);
        self::assertStringContainsString('[expand]', $html);
    }

    /**
     * External source warnings are rendered from data supplied by the remote contest system,
     * including ZIP entry names taken from downloaded submissions.
     *
     * @param array<string, mixed> $content
     */
    #[DataProvider('provideWarningsWithPayload')]
    public function testPrintWarningContentEscapesContent(string $type, array $content): void
    {
        $warning = (new ExternalSourceWarning())
            ->setType($type)
            ->setContent($content);

        $html = $this->twigExtension->printWarningContent($warning);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $html);
    }

    public static function provideWarningsWithPayload(): Generator
    {
        yield 'unsupported action' => [
            ExternalSourceWarning::TYPE_UNSUPORTED_ACTION,
            ['action' => self::XSS_PAYLOAD],
        ];
        yield 'data mismatch in field name' => [
            ExternalSourceWarning::TYPE_DATA_MISMATCH,
            ['diff' => [self::XSS_PAYLOAD => ['us' => 'a', 'external' => 'b']]],
        ];
        yield 'data mismatch in our value' => [
            ExternalSourceWarning::TYPE_DATA_MISMATCH,
            ['diff' => ['name' => ['us' => self::XSS_PAYLOAD, 'external' => 'b']]],
        ];
        yield 'data mismatch in external value' => [
            ExternalSourceWarning::TYPE_DATA_MISMATCH,
            ['diff' => ['name' => ['us' => 'a', 'external' => self::XSS_PAYLOAD]]],
        ];
        yield 'missing dependency type' => [
            ExternalSourceWarning::TYPE_DEPENDENCY_MISSING,
            ['dependencies' => [['type' => self::XSS_PAYLOAD, 'id' => '1']]],
        ];
        yield 'missing dependency id' => [
            ExternalSourceWarning::TYPE_DEPENDENCY_MISSING,
            ['dependencies' => [['type' => 'team', 'id' => self::XSS_PAYLOAD]]],
        ];
        yield 'submission error' => [
            ExternalSourceWarning::TYPE_SUBMISSION_ERROR,
            ['message' => 'Cannot create temporary file for ' . self::XSS_PAYLOAD],
        ];
    }

    /**
     * A missing value keeps its placeholder, which is pre-escaped and must not be escaped again.
     */
    public function testPrintWarningContentKeepsNullPlaceholder(): void
    {
        $warning = (new ExternalSourceWarning())
            ->setType(ExternalSourceWarning::TYPE_DATA_MISMATCH)
            ->setContent(['diff' => ['name' => ['us' => null, 'external' => 'other']]]);

        $html = $this->twigExtension->printWarningContent($warning);

        self::assertStringContainsString('<code>&lt;null&gt;</code>', $html);
        self::assertStringNotContainsString('&amp;lt;null&amp;gt;', $html);
        self::assertStringContainsString('<code>other</code>', $html);
    }


    public function testInteractiveLogRendersRows(): void
    {
        $html = $this->twigExtension->interactiveLog('[1.234/5]>: hello');

        self::assertStringContainsString('<td>1.234</td>', $html);
        self::assertStringContainsString('hello', $html);
    }

    /**
     * The log is parsed positionally, so a desynchronised parse can put arbitrary bytes from
     * the log into the time column.
     */
    public function testInteractiveLogEscapesTimeColumn(): void
    {
        $html = $this->twigExtension->interactiveLog('[' . self::XSS_PAYLOAD . '/5]>: hello');

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $html);
    }

    public function testInteractiveLogEscapesContent(): void
    {
        $payload = self::XSS_PAYLOAD;
        $html    = $this->twigExtension->interactiveLog(sprintf('[1.234/%d]>: %s', strlen($payload), $payload));

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $html);
    }


    #[DataProvider('provideResults')]
    public function testPrintResultUsesExpectedStyle(string $result, bool $jury, string $expected): void
    {
        self::assertSame($expected, $this->twigExtension->printResult($result, true, $jury));
    }

    public static function provideResults(): Generator
    {
        yield 'correct' => ['correct', false, '<span class="sol sol_correct">correct</span>'];
        yield 'wrong answer' => ['wrong-answer', false, '<span class="sol sol_incorrect">wrong-answer</span>'];
        yield 'queued for a team' => ['queued', false, '<span class="sol sol_queued">pending</span>'];
        yield 'queued for the jury' => ['queued', true, '<span class="sol sol_queued">queued</span>'];
        yield 'internal error hidden from teams' => ['internal', false, '<span class="sol sol_queued">pending</span>'];
        yield 'internal error for the jury' => ['internal', true, '<span class="sol sol_internal">internal</span>'];
    }

    public function testPrintResultShowsPendingForEmptyResult(): void
    {
        self::assertSame('<span class="sol sol_queued">pending</span>', $this->twigExtension->printResult(null));
        self::assertSame(
            '<span class="sol sol_queued">judging</span>',
            $this->twigExtension->printResult(null, true, true)
        );
    }

    public function testPrintResultMarksInvalidJudgingsAsDisabled(): void
    {
        self::assertSame(
            '<span class="sol disabled">correct</span>',
            $this->twigExtension->printResult('correct', false)
        );
    }

    /**
     * Unknown results fall through to the default branch, which used to echo them verbatim.
     */
    public function testPrintResultEscapesUnknownResult(): void
    {
        $html = $this->twigExtension->printResult(self::XSS_PAYLOAD);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $html);
    }

    public function testPrintValidJuryResultShowsJuryResult(): void
    {
        self::assertSame(
            '<span class="sol sol_internal">internal</span>',
            $this->twigExtension->printValidJuryResult('internal')
        );
    }

    #[DataProvider('provideStatuses')]
    public function testStatusIcon(string $status, string $expectedIcon): void
    {
        $html = TwigExtension::statusIcon($status);

        self::assertStringContainsString(sprintf('fa-%s-circle', $expectedIcon), $html);
        self::assertStringContainsString(sprintf('<span class="sr-only">%s</span>', $status), $html);
    }

    public static function provideStatuses(): Generator
    {
        yield ['noconn', 'question'];
        yield ['crit', 'times'];
        yield ['warn', 'exclamation'];
        yield ['ok', 'check'];
    }

    public function testStatusIconEscapesUnknownStatus(): void
    {
        $html = TwigExtension::statusIcon(self::XSS_PAYLOAD);

        self::assertStringNotContainsString('<img', $html);
        self::assertSame('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $html);
    }



    public function testPrintHostEscapes(): void
    {
        $html = $this->twigExtension->printHost(self::XSS_PAYLOAD, true);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $html);
    }


    public function testPrintHostsEscapes(): void
    {
        $html = $this->twigExtension->printHosts([self::XSS_PAYLOAD, 'judgehost']);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img', $html);
    }

    /**
     * The testcase title lists the original input filename and the description, both of which
     * come out of the imported problem archive, and it is built into a title attribute. Its
     * sibling `testcaseResults` escapes the same description.
     */
    public function testDisplayTestcaseResultsEscapesTheTitle(): void
    {
        $html = $this->twigExtension->displayTestcaseResults(
            [$this->testcase(description: '" onmouseover="alert(1)')],
            false
        );

        self::assertStringNotContainsString('onmouseover', strip_tags($html));
        self::assertStringContainsString('&quot; onmouseover=&quot;alert(1)', $html);
    }

    public function testDisplayTestcaseResultsEscapesTheOriginalFilename(): void
    {
        $html = $this->twigExtension->displayTestcaseResults(
            [$this->testcase(filename: '" onmouseover="alert(1)')],
            false
        );

        self::assertStringContainsString('&quot; onmouseover=&quot;alert(1)', $html);
    }

    public function testDisplayTestcaseResultsShowsRankAndPendingState(): void
    {
        $html = $this->twigExtension->displayTestcaseResults(
            [$this->testcase(description: 'the description', filename: 'first.in')],
            false
        );

        self::assertStringContainsString('title="#1, name: first.in, desc: the description"', $html);
        self::assertStringContainsString('href="#run-1"', $html);
        self::assertStringContainsString('badge-testcase', $html);
    }

    private function testcase(string $description = '', string $filename = '', int $rank = 1): TestcaseEntity
    {
        $testcase = $this->createMock(TestcaseEntity::class);
        $testcase->method('getSample')->willReturn(true);
        $testcase->method('getFirstJudgingRun')->willReturn(null);
        $testcase->method('getRank')->willReturn($rank);
        $testcase->method('getOrigInputFilename')->willReturn($filename);
        $testcase->method('getDescription')->willReturn($description);

        return $testcase;
    }

    /**
     * Problem labels are only validated to be non-blank, and the badge is shown on the public
     * scoreboard.
     */
    public function testProblemBadgeEscapesTheShortname(): void
    {
        $problem = $this->createMock(ContestProblem::class);
        $problem->method('getColor')->willReturn('#ff0000');
        $problem->method('getShortname')->willReturn(self::XSS_PAYLOAD);

        $html = $this->twigExtension->problemBadge($problem);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $html);
    }


    /**
     * An unknown colour falls back to a fixed one rather than reaching the style attribute.
     */
    public function testProblemBadgeIgnoresAnUnparseableColour(): void
    {
        $problem = $this->createMock(ContestProblem::class);
        $problem->method('getColor')->willReturn('"><script>alert(1)</script>');
        $problem->method('getShortname')->willReturn('A');

        $html = $this->twigExtension->problemBadge($problem);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('background-color: #F5F5F5', $html);
    }

    /**
     * The style lands in a <style> block on the scoreboard, so a colour that cannot be parsed
     * must fall back to the default instead of being passed through.
     */
    public function testProblemBadgeStyleIgnoresAnUnparseableColour(): void
    {
        $problem = $this->createMock(ContestProblem::class);
        $problem->method('getColor')->willReturn('"><script>alert(1)</script>');

        $style = $this->twigExtension->problemBadgeStyle($problem);

        self::assertStringNotContainsString('<', $style);
        self::assertStringNotContainsString('"', $style);
        self::assertStringContainsString('background-color: #F5F5F5', $style);
    }

    /**
     * The variables land in a style attribute, so a colour that cannot be parsed must not get
     * through either.
     */
    public function testProblemBadgeVarsIgnoresAnUnparsableColour(): void
    {
        $problem = $this->createMock(ContestProblem::class);
        // An unparsable or malicious colour must not break out of the style attribute.
        $problem->method('getColor')->willReturn('"><script>alert(1)</script>');

        $vars = $this->twigExtension->problemBadgeVars($problem);

        self::assertStringNotContainsString('<', $vars);
        self::assertStringNotContainsString('"', $vars);
        self::assertStringContainsString('--badge-bg: #F5F5F5', $vars);
    }

    /**
     * The submission's external id lands in a script block, and in shadow mode it comes from
     * the remote CCS without ever passing the validator.
     */
    public function testShowDiffEncodesTheSubmissionId(): void
    {
        $this->serializer
            ->method('serialize')
            ->willReturnCallback(fn(mixed $data): string => json_encode($data));

        $html = $this->twigExtension->showDiff('editor1', 'diff-main.c', "');alert(1);//", 'main.c', []);

        // json_encode also escapes the slashes, which is what keeps a </script> out of it.
        self::assertStringContainsString('const submissionId = "\');alert(1);\\/\\/";', $html);
        self::assertStringNotContainsString("const submissionId = '", $html);
    }

    /**
     * Source code and filenames are embedded inside script tags, so <, > and & must be hex-encoded
     * to prevent sequences like <!--<script> from breaking HTML script parsing.
     */
    public function testCodeEditorAndShowDiffHexEncodeJsonForScript(): void
    {
        $expectedContext = ['json_encode_options' => JSON_HEX_TAG | JSON_HEX_AMP];
        $this->serializer
            ->expects(self::exactly(4))
            ->method('serialize')
            ->with(self::anything(), 'json', $expectedContext)
            ->willReturnCallback(
                fn(mixed $data, string $format, array $context): string => json_encode($data, $context['json_encode_options'])
            );

        $payload    = '<!--<script>&</script>';
        $editorHtml = $this->twigExtension->codeEditor($payload, '0', null, false, '', $payload);
        $diffHtml   = $this->twigExtension->showDiff('editor1', 'diff-1', $payload, 'main.c', [
            ['rank' => 0, 'filename' => $payload, 'source' => $payload],
        ]);

        foreach ([$editorHtml, $diffHtml] as $html) {
            self::assertStringNotContainsString('<!--<script>', $html);
            self::assertStringNotContainsString('</script>&', $html);
            self::assertStringContainsString('\u003C!--\u003Cscript\u003E\u0026\u003C\/script\u003E', $html);
        }
    }

    /**
     * runDiff renders the output a contestant's program produced next to the reference output.
     */
    public function testRunDiffEscapesBothSides(): void
    {
        $cases = [
            [self::XSS_PAYLOAD, 'expected'],
            ['actual', self::XSS_PAYLOAD],
            [self::XSS_PAYLOAD . ' actual', self::XSS_PAYLOAD . ' expected'],
        ];
        foreach ($cases as [$team, $reference]) {
            $html = $this->twigExtension->runDiff([
                'output_run'       => $team,
                'output_reference' => $reference,
            ]);

            self::assertStringNotContainsString('<img', $html);
            self::assertStringContainsString('&lt;img', $html);
        }
    }

    private function createMockContest(float $startTime, float $endTime): Contest&MockObject
    {
        $contest = $this->createMock(Contest::class);
        $contest->method('getEndtime')->willReturn($endTime);
        $contest->method('getContestTime')->willReturnCallback(
            static fn(float $time): float => $time - $startTime
        );
        return $contest;
    }

    private function configureTimeSettings(bool $showRelativeTime): void
    {
        $this->config->method('get')->willReturnCallback(
            static fn(string $name): mixed => match ($name) {
                'show_relative_time' => $showRelativeTime,
                'time_format'        => 'H:i',
                default              => null,
            }
        );
    }

    #[DataProvider('providePrinttimeCases')]
    public function testPrinttime(
        float $offsetSeconds,
        bool $showRelativeTime,
        ?bool $maskOutsideContest,
        ?string $expected,
    ): void {
        $startTime = 1700000000.0;
        $contest   = $this->createMockContest($startTime, $startTime + 5 * 3600);
        $timestamp = $startTime + $offsetSeconds;
        $this->configureTimeSettings($showRelativeTime);

        $actual = $maskOutsideContest === null
            ? $this->twigExtension->printtime($timestamp, null, $contest)
            : $this->twigExtension->printtime($timestamp, null, $contest, $maskOutsideContest);

        self::assertSame($expected ?? Utils::printtime($timestamp, 'H:i'), $actual);
    }

    public static function providePrinttimeCases(): Generator
    {
        yield 'default unmasked absolute after contest' => [5 * 3600 + 300.0, false, null, null];
        yield 'default unmasked relative before contest' => [-300.0, true, null, '-0:05'];
        yield 'default unmasked relative after contest'  => [5 * 3600 + 300.0, true, null, '5:05'];
        yield 'masked absolute before contest'           => [-300.0, false, true, 'Before contest'];
        yield 'masked absolute after contest'            => [5 * 3600 + 300.0, false, true, 'After contest'];
        yield 'masked relative at exact end'             => [5 * 3600.0, true, true, '5:00'];
    }

    public function testPrinttimeHover(): void
    {
        $startTime  = 1700000000.0;
        $endTime    = $startTime + 5 * 3600;
        $beforeTime = $startTime - 600.0;
        $duringTime = $startTime + 3600.0;
        $afterTime  = $endTime + 600.0;
        $contest    = $this->createMockContest($startTime, $endTime);
        $this->configureTimeSettings(false);

        $hover = static fn(float $t): string => '<span title="' . Utils::printtime($t, 'Y-m-d H:i:s (T)') . '">'
            . Utils::printtime($t, 'H:i') . '</span>';

        self::assertSame($hover($afterTime), $this->twigExtension->printtimeHover($afterTime, $contest));
        self::assertSame('Before contest', $this->twigExtension->printtimeHover($beforeTime, $contest, true));
        self::assertSame($hover($duringTime), $this->twigExtension->printtimeHover($duringTime, $contest, true));
        self::assertSame('After contest', $this->twigExtension->printtimeHover($afterTime, $contest, true));
        self::assertSame($hover($duringTime), $this->twigExtension->printtimeHover($duringTime, null, true));
    }

}
