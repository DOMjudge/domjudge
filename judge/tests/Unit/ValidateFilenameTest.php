<?php declare(strict_types=1);

namespace DOMjudge\Tests\Unit;

use DOMjudge\JudgeDaemon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class ValidateFilenameTest extends TestCase
{
    private ?JudgeDaemon $daemon = null;
    private ?ReflectionMethod $method = null;

    protected function setUp(): void
    {
        $reflection = new ReflectionClass(JudgeDaemon::class);
        $this->daemon = $reflection->newInstanceWithoutConstructor();
        $this->method = $reflection->getMethod('isValidFilename');
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function filenameProvider(): array
    {
        return [
            'plain file' => ['build', true],
            'file with spaces' => ['my solution.py', true],
            'empty' => ['', false],
            'current dir' => ['.', false],
            'parent dir' => ['..', false],
            'parent traversal' => ['../.deployed', false],
            'nested path' => ['subdir/run', false],
            'absolute path' => ['/etc/passwd', false],
            'nul byte' => ["run\0.txt", false],
        ];
    }

    #[DataProvider('filenameProvider')]
    public function testIsValidFilename(string $filename, bool $expected): void
    {
        $this->assertSame($expected, $this->method->invoke($this->daemon, $filename));
    }
}
