<?php declare(strict_types=1);

namespace DOMjudge\Tests\Unit;

use DOMjudge\JudgeDaemon;
use DOMjudge\Verdict;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * @phpstan-type TimeLimit array{cpu: array{0: string, 1: string}, wall: array{0: string, 1: string}}
 * @phpstan-import-type RunConfig from JudgeDaemon
 * @phpstan-import-type CompareConfig from JudgeDaemon
 */
class TestcaseRunInternalTest extends TestCase
{
    private ?JudgeDaemon $daemon = null;
    private ?ReflectionMethod $method = null;
    private string $tempDir;
    private string $originalCwd;

    protected function setUp(): void
    {
        $this->originalCwd = getcwd();

        $reflection = new ReflectionClass(JudgeDaemon::class);
        $this->daemon = $reflection->newInstanceWithoutConstructor();
        $this->method = $reflection->getMethod('testcaseRunInternal');

        // Initialize the runuser and rungroup properties that testcaseRunInternal now uses
        $runuserProperty = $reflection->getProperty('runuser');
        $runuserProperty->setValue($this->daemon, RUNUSER);

        $rungroupProperty = $reflection->getProperty('rungroup');
        $rungroupProperty->setValue($this->daemon, RUNGROUP);

        $this->tempDir = sys_get_temp_dir() . '/domjudge-test-' . uniqid();
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        $this->recursiveDelete($this->tempDir);
    }

    private function recursiveDelete(string $dir): void
    {
        if (is_dir($dir)) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /**
     * @param TimeLimit $timelimit
     * @param RunConfig|null $run_config
     * @param CompareConfig|null $compare_config
     */
    private function callTestcaseRunInternal(
        string $input,
        string $output,
        array $timelimit,
        string $passdir,
        string $run_runpath,
        bool $combined_run_compare,
        string $compare_runpath,
        ?string $compare_args,
        ?array $run_config = null,
        ?array $compare_config = null,
        int $output_storage_limit = -1
    ): Verdict {
        $run_config = $run_config ?? $this->defaultRunConfig();
        $compare_config = $compare_config ?? $this->defaultCompareConfig();

        return $this->method->invoke(
            $this->daemon,
            $input,
            $output,
            $timelimit,
            $passdir,
            $run_runpath,
            $combined_run_compare,
            $compare_runpath,
            $compare_args,
            $run_config,
            $compare_config,
            null,
            $output_storage_limit
        );
    }

    /**
     * @return array{memory_limit: int, output_limit: int, process_limit: int}
     */
    private function defaultRunConfig(): array
    {
        return [
            'memory_limit' => 2097152,
            'output_limit' => 8192,
            'process_limit' => 64,
        ];
    }

    /**
     * @return array{script_timelimit: int, script_memory_limit: int, script_filesize_limit: int}
     */
    private function defaultCompareConfig(): array
    {
        return [
            'script_timelimit' => 30,
            'script_memory_limit' => 2097152,
            'script_filesize_limit' => 2621440,
        ];
    }

    private function createTestFile(string $name, string $content = ''): string
    {
        $path = $this->tempDir . '/' . $name;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($path, $content);
        return $path;
    }

    private function createExecutable(string $name, string $body = 'exit 0'): string
    {
        $path = $this->createTestFile($name, "#!/bin/sh\n$body\n");
        chmod($path, 0755);
        return $path;
    }

    private function createPassDir(): string
    {
        $passdir = $this->tempDir . '/passdir';
        mkdir($passdir, 0755, true);
        mkdir($passdir . '/execdir', 0755, true);
        $program = $passdir . '/execdir/program';
        file_put_contents($program, "#!/bin/sh\necho test\n");
        chmod($program, 0755);
        return $passdir;
    }

    /**
     * @return TimeLimit
     */
    private function defaultTimelimit(): array
    {
        return [
            'cpu' => ['5', '10'],
            'wall' => ['10', '20'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function missingFileProvider(): array
    {
        return [
            'input file not found' => ['input', '/nonexistent/input.txt'],
            'output file not found' => ['output', '/nonexistent/output.txt'],
            'passdir not found' => ['passdir', '/nonexistent/passdir'],
        ];
    }

    /**
     * @dataProvider missingFileProvider
     */
    public function testMissingFileReturnsInternalError(string $which, string $badPath): void
    {
        $input = $which === 'input' ? $badPath : $this->createTestFile('testdata.in', 'test input');
        $output = $which === 'output' ? $badPath : $this->createTestFile('testdata.out', 'expected output');
        $passdir = $which === 'passdir' ? $badPath : $this->createPassDir();
        $run = $this->createExecutable('run.sh');
        $compare = $this->createExecutable('compare.sh');

        $result = $this->callTestcaseRunInternal(
            $input,
            $output,
            $this->defaultTimelimit(),
            $passdir,
            $run,
            false,
            $compare,
            null
        );

        $this->assertEquals(Verdict::INTERNAL_ERROR, $result);
    }

    public function testPassdirNotWritableReturnsInternalError(): void
    {
        $input = $this->createTestFile('testdata.in', 'test input');
        $output = $this->createTestFile('testdata.out', 'expected output');
        $passdir = $this->tempDir . '/readonly_passdir';
        mkdir($passdir, 0555, true);
        $run = $this->createExecutable('run.sh');
        $compare = $this->createExecutable('compare.sh');

        $result = $this->callTestcaseRunInternal(
            $input,
            $output,
            $this->defaultTimelimit(),
            $passdir,
            $run,
            false,
            $compare,
            null
        );

        chmod($passdir, 0755);

        $this->assertEquals(Verdict::INTERNAL_ERROR, $result);
    }

    public function testPassdirNotExecutableReturnsInternalError(): void
    {
        $input = $this->createTestFile('testdata.in', 'test input');
        $output = $this->createTestFile('testdata.out', 'expected output');
        $passdir = $this->tempDir . '/noexec_passdir';
        mkdir($passdir, 0666, true);
        $run = $this->createExecutable('run.sh');
        $compare = $this->createExecutable('compare.sh');

        $result = $this->callTestcaseRunInternal(
            $input,
            $output,
            $this->defaultTimelimit(),
            $passdir,
            $run,
            false,
            $compare,
            null
        );

        chmod($passdir, 0755);

        $this->assertEquals(Verdict::INTERNAL_ERROR, $result);
    }

    public function testProgramNotExecutableReturnsInternalError(): void
    {
        $input = $this->createTestFile('testdata.in', 'test input');
        $output = $this->createTestFile('testdata.out', 'expected output');
        $passdir = $this->createPassDir();
        chmod($passdir . '/execdir/program', 0644);
        $run = $this->createExecutable('run.sh');
        $compare = $this->createExecutable('compare.sh');

        $result = $this->callTestcaseRunInternal(
            $input,
            $output,
            $this->defaultTimelimit(),
            $passdir,
            $run,
            false,
            $compare,
            null
        );

        $this->assertEquals(Verdict::INTERNAL_ERROR, $result);
    }

    public function testRunScriptNotExecutableReturnsInternalError(): void
    {
        $input = $this->createTestFile('testdata.in', 'test input');
        $output = $this->createTestFile('testdata.out', 'expected output');
        $passdir = $this->createPassDir();
        $run = $this->createTestFile('run.sh', "#!/bin/sh\nexit 0\n");
        $compare = $this->createExecutable('compare.sh');

        $result = $this->callTestcaseRunInternal(
            $input,
            $output,
            $this->defaultTimelimit(),
            $passdir,
            $run,
            false,
            $compare,
            null
        );

        $this->assertEquals(Verdict::INTERNAL_ERROR, $result);
    }

    public function testCompareScriptNotExecutableReturnsInternalError(): void
    {
        $input = $this->createTestFile('testdata.in', 'test input');
        $output = $this->createTestFile('testdata.out', 'expected output');
        $passdir = $this->createPassDir();
        $run = $this->createExecutable('run.sh');
        $compare = $this->createTestFile('compare.sh', "#!/bin/sh\nexit 42\n");

        $result = $this->callTestcaseRunInternal(
            $input,
            $output,
            $this->defaultTimelimit(),
            $passdir,
            $run,
            false,
            $compare,
            null
        );

        $this->assertEquals(Verdict::INTERNAL_ERROR, $result);
    }

    private function createNestedPassDir(string $name = 'judging/testcase00001/1'): string
    {
        $this->createExecutable($name . '/execdir/program', 'echo test');
        return $this->tempDir . '/' . $name;
    }

    /**
     * @param array<string, string|int|float> $fields
     */
    private function createMetaFile(string $name, array $fields): string
    {
        $lines = array_map(
            static fn(string $key, string|int|float $value): string => "$key: $value",
            array_keys($fields),
            $fields
        );
        return $this->createTestFile($name, implode("\n", $lines) . "\n");
    }

    private function createInspectRunScript(string $name, string $observedFile, string $statTarget, int $exitCode = 0): string
    {
        $programMeta = $this->createMetaFile($name . '.program.meta', [
            'exitcode' => 0,
            'cpu-time' => '0.001',
            'wall-time' => '0.001',
            'memory-bytes' => 1024,
            'time-result' => '',
            'stdout-bytes' => 0,
            'stderr-bytes' => 0,
        ]);
        $compareMeta = $this->createMetaFile($name . '.compare.meta', [
            'exitcode' => 42,
        ]);

        return $this->createExecutable($name, implode("\n", [
            "stat -c '%a' " . escapeshellarg($statTarget) . ' > ' . escapeshellarg($observedFile),
            'cp ' . escapeshellarg($programMeta) . ' program.meta',
            'cp ' . escapeshellarg($compareMeta) . ' compare.meta',
            "exit $exitCode",
        ]));
    }

    /**
     * @param callable(): void $callback
     */
    private function withDummyRunpipe(callable $callback): void
    {
        $createdBindir = false;
        $createdRunpipe = false;
        if (!is_dir(BINDIR)) {
            mkdir(BINDIR, 0755, true);
            $createdBindir = true;
        }
        $runpipePath = BINDIR . '/runpipe';
        if (!file_exists($runpipePath)) {
            file_put_contents($runpipePath, "#!/bin/sh\nexit 0\n");
            chmod($runpipePath, 0755);
            $createdRunpipe = true;
        }

        try {
            $callback();
        } finally {
            if ($createdRunpipe && file_exists($runpipePath)) {
                unlink($runpipePath);
            }
            if ($createdBindir && is_dir(BINDIR)) {
                @rmdir(BINDIR);
            }
        }
    }

    public function testRestrictsTestdataInPermissionsDuringRun(): void
    {
        $input = $this->createTestFile('input.in', 'secret input');
        $output = $this->createTestFile('output.ans', 'expected output');

        // Non-interactive run: testdata.in is 0600 while the submission executes.
        $passdir = $this->createNestedPassDir('judging_std/testcase00001/1');
        $observedStd = $this->tempDir . '/observed_testdata_std.txt';
        $runStd = $this->createInspectRunScript('run_testdata_std.sh', $observedStd, 'testdata.in');
        $compare = $this->createExecutable('compare.sh');

        $this->callTestcaseRunInternal(
            $input,
            $output,
            $this->defaultTimelimit(),
            $passdir,
            $runStd,
            false,
            $compare,
            null
        );

        $this->assertFileExists($observedStd);
        $this->assertSame('600', trim((string)file_get_contents($observedStd)));

        // Interactive run: testdata.in is 0600 while the submission executes.
        $this->withDummyRunpipe(function () use ($input, $output): void {
            $passInteractive = $this->createNestedPassDir('judging_int/testcase00001/1');
            $observedInt = $this->tempDir . '/observed_testdata_int.txt';
            $runInt = $this->createInspectRunScript('run_testdata_int.sh', $observedInt, 'testdata.in', 42);

            $result = $this->callTestcaseRunInternal(
                $input,
                $output,
                $this->defaultTimelimit(),
                $passInteractive,
                $runInt,
                true,
                '',
                null
            );

            $this->assertEquals(Verdict::CORRECT, $result);
            $this->assertFileExists($observedInt);
            $this->assertSame('600', trim((string)file_get_contents($observedInt)));
        });
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: int}>
     */
    public static function feedbackPermissionProvider(): array
    {
        return [
            'non-interactive first pass' => [false, false, 0755],
            'non-interactive multi-pass' => [false, true, 0755],
            'interactive first pass' => [true, false, 0700],
            'interactive multi-pass' => [true, true, 0700],
        ];
    }

    /**
     * @dataProvider feedbackPermissionProvider
     */
    public function testRestrictsFeedbackPermissionsDuringRun(
        bool $interactive,
        bool $preexistingFeedback,
        int $expectedPostPerms
    ): void {
        $input = $this->createTestFile('input.in', 'secret input');
        $output = $this->createTestFile('output.ans', 'expected output');
        $passdir = $this->createNestedPassDir();
        if ($preexistingFeedback) {
            mkdir($passdir . '/feedback', 0755, true);
            file_put_contents($passdir . '/feedback/prev.txt', 'previous pass feedback');
            chmod($passdir . '/feedback/prev.txt', 0644);
        }

        $observed = $this->tempDir . '/observed_feedback.txt';
        $run = $this->createInspectRunScript('run_feedback.sh', $observed, 'feedback', $interactive ? 42 : 0);
        $compare = $interactive ? '' : $this->createExecutable('compare.sh');

        $result = null;
        $invoke = function () use (&$result, $input, $output, $passdir, $run, $interactive, $compare): void {
            $result = $this->callTestcaseRunInternal(
                $input,
                $output,
                $this->defaultTimelimit(),
                $passdir,
                $run,
                $interactive,
                $compare,
                null
            );
        };
        if ($interactive) {
            $this->withDummyRunpipe($invoke);
            $this->assertEquals(Verdict::CORRECT, $result);
        } else {
            $invoke();
        }

        $this->assertFileExists($observed);
        $this->assertSame('700', trim((string)file_get_contents($observed)));

        // Re-enable traverse on $passdir (locked to 0700 in finally) to inspect post-run feedback/.
        chmod($passdir, 0755);
        clearstatcache(true);
        $this->assertSame($expectedPostPerms, fileperms($passdir . '/feedback') & 0777);
    }

    public function testTruncatesValidatorAndRunguardOutputsToStorageLimit(): void
    {
        $input = $this->createTestFile('input.in', 'input');
        $output = $this->createTestFile('output.ans', 'output');
        $passdir = $this->createNestedPassDir('judging_trunc/testcase00001/1');

        $programMeta = $this->createMetaFile('trunc.program.meta', [
            'exitcode' => 0,
            'cpu-time' => '0.001',
            'wall-time' => '0.001',
            'memory-bytes' => 1024,
            'time-result' => '',
            'stdout-bytes' => 0,
            'stderr-bytes' => 0,
        ]);
        $compareMeta = $this->createMetaFile('trunc.compare.meta', [
            'exitcode' => 42,
        ]);

        $limit = 32;
        $longA = str_repeat('A', 200);
        $longB = str_repeat('B', 200);
        $longC = str_repeat('C', 200);
        $longD = str_repeat('D', 200);

        $run = $this->createExecutable('run_trunc.sh', implode("\n", [
            'cp ' . escapeshellarg($programMeta) . ' program.meta',
            'cp ' . escapeshellarg($compareMeta) . ' compare.meta',
            'printf %s ' . escapeshellarg($longA) . ' > feedback/judgeerror.txt',
            'printf %s ' . escapeshellarg($longB) . ' > compare.tmp',
            'printf %s ' . escapeshellarg($longC) . ' > compare.err',
            'printf %s ' . escapeshellarg($longD) . ' >&2',
            'exit 42',
        ]));

        $this->withDummyRunpipe(function () use ($input, $output, $passdir, $run, $limit): void {
            $result = $this->callTestcaseRunInternal(
                $input,
                $output,
                $this->defaultTimelimit(),
                $passdir,
                $run,
                true,
                '',
                null,
                null,
                null,
                $limit
            );
            $this->assertEquals(Verdict::CORRECT, $result);
        });

        chmod($passdir, 0755);
        $judgeMessage = (string)file_get_contents($passdir . '/feedback/judgemessage.txt');
        $systemOut = (string)file_get_contents($passdir . '/system.out');

        $this->assertSame(3, substr_count($judgeMessage, "[output storage truncated after {$limit} B]"));
        $this->assertStringNotContainsString($longA, $judgeMessage);
        $this->assertStringNotContainsString($longB, $judgeMessage);
        $this->assertStringNotContainsString($longC, $judgeMessage);

        $this->assertStringContainsString("[output storage truncated after {$limit} B]", $systemOut);
        $this->assertStringNotContainsString($longD, $systemOut);
    }
}
