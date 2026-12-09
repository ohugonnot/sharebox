<?php

use PHPUnit\Framework\TestCase;

/**
 * Rotation des journaux : même seuil (5 Mo) et même nombre de copies partout.
 */
class LogRotationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sharebox_logrot_test_' . uniqid();
        mkdir($this->dir, 0755, true);
        require_once __DIR__ . '/../functions.php';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->dir);
    }

    public function testLogRotatesOverLimitAndKeepsThreeCopies(): void
    {
        $log = $this->dir . '/tmdb-worker.log';
        file_put_contents($log . '.1', 'one');
        file_put_contents($log . '.2', 'two');
        file_put_contents($log . '.3', 'three');
        file_put_contents($log, str_repeat('x', LOG_ROTATION_SIZE + 1));

        rotate_log_file($log);

        $this->assertFileDoesNotExist($log);
        $this->assertSame(LOG_ROTATION_SIZE + 1, filesize($log . '.1'));
        $this->assertSame('one', file_get_contents($log . '.2'));
        $this->assertSame('two', file_get_contents($log . '.3'));
        $this->assertFileDoesNotExist($log . '.4');
    }

    public function testLogLeftAloneUnderLimit(): void
    {
        $log = $this->dir . '/tmdb-worker.log';
        file_put_contents($log, 'small');

        rotate_log_file($log);

        $this->assertSame('small', file_get_contents($log));
        $this->assertFileDoesNotExist($log . '.1');
    }

    public function testMissingLogIsIgnored(): void
    {
        rotate_log_file($this->dir . '/absent.log');
        $this->assertFileDoesNotExist($this->dir . '/absent.log.1');
    }

    public function testAppendedLogIsCopiedThenEmptiedWhileTheShellKeepsWriting(): void
    {
        $log = $this->dir . '/tmdb-worker.log';
        file_put_contents($log . '.1', 'one');
        file_put_contents($log . '.2', 'two');
        file_put_contents($log . '.3', 'three');
        file_put_contents($log, str_repeat('x', LOG_ROTATION_SIZE + 1));
        $shell = fopen($log, 'a');

        rotate_appended_log_file($log);
        fwrite($shell, "worker output\n");
        fclose($shell);

        $this->assertSame("worker output\n", file_get_contents($log));
        $this->assertSame(LOG_ROTATION_SIZE + 1, filesize($log . '.1'));
        $this->assertSame('one', file_get_contents($log . '.2'));
        $this->assertSame('two', file_get_contents($log . '.3'));
        $this->assertFileDoesNotExist($log . '.4');
        $this->assertFileDoesNotExist($log . '.copy');
    }

    public function testAppendedLogLeftAloneUnderLimit(): void
    {
        $log = $this->dir . '/tmdb-worker.log';
        file_put_contents($log, 'small');

        rotate_appended_log_file($log);

        $this->assertSame('small', file_get_contents($log));
        $this->assertFileDoesNotExist($log . '.1');
    }

    public function testStreamLogRotatesThenWritesToAFreshFile(): void
    {
        $log = $this->dir . '/stream.log';
        file_put_contents($log . '.1', 'one');
        file_put_contents($log . '.2', 'two');
        file_put_contents($log . '.3', 'three');
        file_put_contents($log, str_repeat('x', LOG_ROTATION_SIZE + 1));

        $this->streamLog('after rotation');

        $this->assertSame(LOG_ROTATION_SIZE + 1, filesize($log . '.1'));
        $this->assertSame('one', file_get_contents($log . '.2'));
        $this->assertSame('two', file_get_contents($log . '.3'));
        $this->assertFileDoesNotExist($log . '.4');
        $this->assertStringContainsString('after rotation', file_get_contents($log));
        $this->assertLessThan(200, filesize($log));
    }

    public function testStreamLogAtTheLimitIsAppendedNotRotated(): void
    {
        $log = $this->dir . '/stream.log';
        file_put_contents($log, str_repeat('x', LOG_ROTATION_SIZE));

        $this->streamLog('no rotation');

        $this->assertFileDoesNotExist($log . '.1');
        $this->assertStringEndsWith("no rotation\n", file_get_contents($log));
        $this->assertGreaterThan(LOG_ROTATION_SIZE, filesize($log));
    }

    private function streamLog(string $msg): void
    {
        // STREAM_LOG is false in this process (bootstrap.php): the real path needs its own process.
        $code = 'define("STREAM_LOG", ' . var_export($this->dir . '/stream.log', true) . '); require ' . var_export(realpath(__DIR__ . '/../functions.php'), true) . '; stream_log(' . var_export($msg, true) . ');';
        $this->assertSame('', (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1'), 'stream_log subprocess output');
    }
}
