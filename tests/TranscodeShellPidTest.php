<?php

use PHPUnit\Framework\TestCase;

/**
 * While the hardware encoder is still silent, the handler waits in stream_select for up to
 * 60 s. If the script ends in that window (fatal error, client gone), the shutdown function
 * must already know the shell pid, or proc_close() in the shutdown function waits for ffmpeg.
 * The handler runs in a CLI process; SIGUSR1 stands for the script ending inside the wait.
 */
class TranscodeShellPidTest extends TestCase
{
    private string $work = '';

    protected function setUp(): void
    {
        if (!function_exists('pcntl_signal')) {
            $this->markTestSkipped('pcntl missing');
        }
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('Never run as root: the handler would create root-owned slot files in /tmp');
        }
        $this->work = sys_get_temp_dir() . '/sb_shellpid_' . bin2hex(random_bytes(6));
        mkdir($this->work . '/bin', 0755, true);
        $fixture = $this->work . '/video.mkv';
        file_put_contents($fixture, 'not a real video: ffmpeg is faked');

        $db = $this->work . '/db.sqlite';
        $pdo = new PDO('sqlite:' . $db);
        $pdo->exec('CREATE TABLE probe_cache (path TEXT PRIMARY KEY, mtime INTEGER, result TEXT)');
        $pdo->prepare('INSERT INTO probe_cache (path, mtime, result) VALUES (?, ?, ?)')
            ->execute([$fixture, filemtime($fixture), json_encode(['videoHeight' => 1080, 'audio' => [['index' => 0]]])]);

        // Hardware encoder: records its pid, then stays silent for a long time.
        file_put_contents($this->work . '/bin/ffmpeg', "#!/bin/sh\necho \$\$ > " . escapeshellarg($this->work . '/ffmpeg.pid') . "\nexec sleep 40\n");
        chmod($this->work . '/bin/ffmpeg', 0755);

        $vars = var_export([
            'lock' => $this->work . '/uhd.lock', 'log' => $this->work . '/stream.log', 'db' => $db, 'fixture' => $fixture,
            'functions' => realpath(__DIR__ . '/../functions.php'),
            'handler' => (getenv('SHAREBOX_SHELLPID_HANDLERS_DIR') ?: realpath(__DIR__ . '/../handlers')) . '/stream_transcode.php',
        ], true);
        file_put_contents($this->work . '/run.php', <<<PHP
        <?php
        \$c = $vars;
        define('UHD_LOCK_PATH', \$c['lock']);
        define('PROBE_SLOT_DIR', dirname(\$c['lock']));
        define('STREAM_LOG', \$c['log']);
        define('FFMPEG_HW_ACCEL', 'vaapi');
        define('STREAM_SLOT_DIR', dirname(\$c['lock']));
        define('STREAM_MAX_CONCURRENT', 8);
        require \$c['functions'];
        \$db = new PDO('sqlite:' . \$c['db']);
        \$resolvedPath = \$c['fixture'];
        \$audioTrack = 0; \$startSec = 0; \$seekArgBefore = '';
        \$audioMap = ' -map 0:v:0 -map 0:a:0';
        pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, function () { exit(1); });
        require \$c['handler'];
        PHP);
    }

    protected function tearDown(): void
    {
        if ($this->work !== '' && str_starts_with($this->work, sys_get_temp_dir() . '/sb_shellpid_')) {
            $pid = (int)@file_get_contents($this->work . '/ffmpeg.pid');
            if ($pid > 1) @posix_kill($pid, SIGKILL);
            shell_exec('rm -rf -- ' . escapeshellarg($this->work));
        }
    }

    public function testScriptEndingDuringTheFirstWaitDoesNotWaitForFfmpeg(): void
    {
        $proc = proc_open([PHP_BINARY, $this->work . '/run.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes, null, ['PATH' => $this->work . '/bin:/usr/local/bin:/usr/bin:/bin']);
        $this->assertIsResource($proc);

        $ffmpeg = 0;
        for ($i = 0; $i < 100 && $ffmpeg <= 0; $i++) {
            usleep(50000);
            $ffmpeg = (int)@file_get_contents($this->work . '/ffmpeg.pid');
        }
        $this->assertGreaterThan(0, $ffmpeg, 'the fake encoder never started');
        usleep(300000);   // handler now blocked in stream_select

        $phpPid = proc_get_status($proc)['pid'];
        posix_kill($phpPid, SIGUSR1);
        // Without the shell pid the shutdown function kills nothing and proc_close() waits for
        // the shell, i.e. for ffmpeg: about 40 s here.
        $t = microtime(true);
        while (proc_get_status($proc)['running'] && microtime(true) - $t < 10) usleep(50000);
        $ended = !proc_get_status($proc)['running'];
        if (!$ended) posix_kill($phpPid, SIGKILL);
        proc_close($proc);
        $this->assertTrue($ended, 'the script was still waiting for ffmpeg 10 s after it ended inside the first wait');
    }
}
