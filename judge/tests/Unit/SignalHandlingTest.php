<?php declare(strict_types=1);

namespace DOMjudge\Tests\Unit;

use DOMjudge\JudgeDaemon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

class SignalHandlingTest extends TestCase
{
    private JudgeDaemon $daemon;
    private ReflectionProperty $exitSignalled;
    private ReflectionProperty $gracefulExitSignalled;

    protected function setUp(): void
    {
        if (!defined('SIGTERM')) {
            $this->markTestSkipped('pcntl extension is not available');
        }

        $this->daemon = (new ReflectionClass(JudgeDaemon::class))->newInstanceWithoutConstructor();
        $this->exitSignalled = new ReflectionProperty(JudgeDaemon::class, 'exitsignalled');
        $this->gracefulExitSignalled = new ReflectionProperty(JudgeDaemon::class, 'gracefulexitsignalled');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function gracefulSignalProvider(): iterable
    {
        if (!defined('SIGTERM')) {
            return;
        }

        yield 'SIGHUP' => [SIGHUP];
        yield 'SIGINT' => [SIGINT];
        yield 'SIGTERM' => [SIGTERM];
        yield 'SIGUSR1' => [SIGUSR1];
    }

    #[DataProvider('gracefulSignalProvider')]
    public function testGracefulSignalsSetBothFlags(int $signal): void
    {
        $this->daemon->handleSignal($signal);

        $this->assertTrue($this->exitSignalled->getValue($this->daemon));
        $this->assertTrue($this->gracefulExitSignalled->getValue($this->daemon));
    }

    public function testSigquitTriggersHardExit(): void
    {
        $this->daemon->handleSignal(SIGQUIT);

        $this->assertTrue($this->exitSignalled->getValue($this->daemon));
        $this->assertFalse($this->gracefulExitSignalled->getValue($this->daemon));
    }

    public function testSigquitEscalatesGracefulExitToHardExit(): void
    {
        $this->daemon->handleSignal(SIGTERM);
        $this->daemon->handleSignal(SIGQUIT);

        $this->assertTrue($this->exitSignalled->getValue($this->daemon));
        $this->assertFalse($this->gracefulExitSignalled->getValue($this->daemon));
    }
}
