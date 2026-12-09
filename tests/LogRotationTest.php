<?php

use PHPUnit\Framework\TestCase;

/**
 * Rotation des journaux écrits par redirection shell (tmdb-worker.log) :
 * même seuil (5 Mo) et même nombre de copies que stream.log.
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

    public function testWorkerLogRotatesOverLimitAndKeepsThreeCopies(): void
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

    public function testWorkerLogLeftAloneUnderLimit(): void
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
}
