<?php declare(strict_types=1);

namespace DOMjudge\Tests\Unit;

use DOMjudge\JudgeDaemon;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

class TestcaseCacheHashTest extends TestCase
{
    private ?JudgeDaemon $daemon = null;
    private ?ReflectionMethod $fetchTestcase = null;
    private ?ReflectionMethod $testcaseMatchesHash = null;
    private ?ReflectionMethod $clearTestcaseCache = null;
    private ?ReflectionProperty $verifiedTestcases = null;
    private string $tempDir;

    protected function setUp(): void
    {
        $reflection = new ReflectionClass(JudgeDaemon::class);
        $this->daemon = $reflection->newInstanceWithoutConstructor();
        $this->fetchTestcase = $reflection->getMethod('fetchTestcase');
        $this->testcaseMatchesHash = $reflection->getMethod('testcaseMatchesHash');
        $this->clearTestcaseCache = $reflection->getMethod('clearTestcaseCache');
        $this->verifiedTestcases = $reflection->getProperty('verifiedTestcases');

        $this->tempDir = sys_get_temp_dir() . '/domjudge-test-' . uniqid();
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            exec('rm -rf ' . escapeshellarg($this->tempDir));
        }
    }

    /**
     * @return array{input: string, output: string}
     */
    private function writeCachedTestcase(string $hash, string $input, string $output): array
    {
        $testcasedir = $this->tempDir . '/testcase/42';
        mkdir($testcasedir, 0755, true);
        $tcfile = [
            'input' => $testcasedir . '/' . $hash . '.in',
            'output' => $testcasedir . '/' . $hash . '.out',
        ];
        file_put_contents($tcfile['input'], $input);
        file_put_contents($tcfile['output'], $output);
        return $tcfile;
    }

    /**
     * @param array{input: string, output: string} $tcfile
     */
    private function matchesHash(array $tcfile, string $hash): bool
    {
        return $this->testcaseMatchesHash->invoke($this->daemon, $tcfile, $hash);
    }

    public function testCachedTestcaseMatchingHashIsUsed(): void
    {
        $hash = md5("1 2\n") . '_' . md5("3\n");
        $tcfile = $this->writeCachedTestcase($hash, "1 2\n", "3\n");

        // No endpoint is configured, so this would fail if the testcase was fetched again.
        $result = $this->fetchTestcase->invoke($this->daemon, $this->tempDir, '42', 1, $hash);

        $this->assertSame($tcfile, $result);
    }

    public function testCachedTestcaseIsCheckedOnlyOnce(): void
    {
        $hash = md5("1 2\n") . '_' . md5("3\n");
        $tcfile = $this->writeCachedTestcase($hash, "1 2\n", "3\n");
        $this->assertSame($tcfile, $this->fetchTestcase->invoke($this->daemon, $this->tempDir, '42', 1, $hash));

        // Already checked by this process, so it is neither hashed nor fetched again.
        file_put_contents($tcfile['input'], "1 3\n");
        $result = $this->fetchTestcase->invoke($this->daemon, $this->tempDir, '42', 1, $hash);

        $this->assertSame($tcfile, $result);
    }

    public function testClearingTestcaseCacheForgetsCheckedTestcases(): void
    {
        $hash = md5("1 2\n") . '_' . md5("3\n");
        $this->writeCachedTestcase($hash, "1 2\n", "3\n");
        $this->fetchTestcase->invoke($this->daemon, $this->tempDir, '42', 1, $hash);
        $this->assertCount(1, $this->verifiedTestcases->getValue($this->daemon));

        $this->assertTrue($this->clearTestcaseCache->invoke($this->daemon, $this->tempDir));

        $this->assertSame([], $this->verifiedTestcases->getValue($this->daemon));
    }

    public function testMatchingTestcaseFilesMatchHash(): void
    {
        $hash = md5("1 2\n") . '_' . md5("3\n");
        $tcfile = $this->writeCachedTestcase($hash, "1 2\n", "3\n");

        $this->assertTrue($this->matchesHash($tcfile, $hash));
    }

    public function testChangedInputDoesNotMatchHash(): void
    {
        $hash = md5("1 2\n") . '_' . md5("3\n");
        $tcfile = $this->writeCachedTestcase($hash, "1 3\n", "3\n");

        $this->assertFalse($this->matchesHash($tcfile, $hash));
    }

    public function testChangedOutputDoesNotMatchHash(): void
    {
        $hash = md5("1 2\n") . '_' . md5("3\n");
        $tcfile = $this->writeCachedTestcase($hash, "1 2\n", "");

        $this->assertFalse($this->matchesHash($tcfile, $hash));
    }

    public function testSwappedFilesDoNotMatchHash(): void
    {
        $hash = md5("1 2\n") . '_' . md5("3\n");
        $tcfile = $this->writeCachedTestcase($hash, "3\n", "1 2\n");

        $this->assertFalse($this->matchesHash($tcfile, $hash));
    }
}
