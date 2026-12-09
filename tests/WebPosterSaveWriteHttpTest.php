<?php

use PHPUnit\Framework\TestCase;

/**
 * imagejpeg() answers true on a write cut short by a full disk or a size limit, so
 * web_poster_save used to report success and hand out the URL of an empty poster.
 * The server runs under a 0-byte file size limit (SIGXFSZ ignored), which gives the same
 * silent truncation as a full disk (so the log line cannot be written either); the image itself comes from a second local server.
 */
class WebPosterSaveWriteHttpTest extends TestCase
{
    /** @var resource|null */
    private static $imgProc = null;
    /** @var resource|null */
    private static $appProc = null;
    private static int $imgPort = 0;
    private static int $appPort = 0;
    private static string $work = '';

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) return 0;
        $port = (int)explode(':', stream_socket_get_name($probe, false))[1];
        fclose($probe);
        return $port;
    }

    /** @return resource|null */
    private static function serve(int $port, string $router, string $prefix = '')
    {
        $cmd = sprintf('%sexec %s -S 127.0.0.1:%d %s', $prefix, escapeshellarg(PHP_BINARY), $port, escapeshellarg($router));
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
        for ($i = 0; $i < 50; $i++) {
            $fp = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
            if ($fp) { fclose($fp); return $proc; }
            usleep(100000);
        }
        return null;
    }

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('imagecreatefromstring')) {
            self::markTestSkipped('PHP gd extension missing');
        }
        self::$work = sys_get_temp_dir() . '/sb_wps_' . bin2hex(random_bytes(6));
        mkdir(self::$work . '/data', 0755, true);
        ob_start();
        imagepng(imagecreatetruecolor(400, 600));
        file_put_contents(self::$work . '/src.png', ob_get_clean());

        file_put_contents(self::$work . '/img.php', "<?php header('Content-Type: image/png'); readfile(" . var_export(self::$work . '/src.png', true) . ");");
        $vars = var_export(['root' => realpath(__DIR__ . '/..'), 'db' => self::$work . '/data/share.db', 'log' => self::$work . '/data/stream.log'], true);
        file_put_contents(self::$work . '/app.php', <<<PHP
        <?php
        \$c = $vars;
        define('DB_PATH', \$c['db']);
        define('STREAM_LOG', \$c['log']);
        define('TMDB_API_KEY', 'test');
        require \$c['root'] . '/functions.php';
        require \$c['root'] . '/db.php';
        require \$c['root'] . '/handlers/tmdb.php';
        PHP);

        self::$imgPort = self::freePort();
        self::$appPort = self::freePort();
        if (!self::$imgPort || !self::$appPort) {
            self::cleanUp();
            self::markTestSkipped('Cannot allocate a local port');
        }
        self::$imgProc = self::serve(self::$imgPort, self::$work . '/img.php');
        // Size limit in 512-byte blocks; the shell ignores SIGXFSZ, so the write fails instead of killing PHP.
        self::$appProc = self::$imgProc === null ? null
            : self::serve(self::$appPort, self::$work . '/app.php', "trap '' XFSZ; ulimit -f 0; ");
        if (self::$appProc === null) {
            self::cleanUp();
            self::markTestSkipped('php -S did not start');
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::cleanUp();
    }

    private static function cleanUp(): void
    {
        foreach ([self::$appProc, self::$imgProc] as $p) {
            if (!is_resource($p)) continue;
            $s = proc_get_status($p);
            if ($s['running']) {
                @posix_kill($s['pid'], SIGTERM);
                for ($i = 0; $i < 20 && proc_get_status($p)['running']; $i++) usleep(50000);
                if (proc_get_status($p)['running']) @posix_kill($s['pid'], SIGKILL);
            }
            proc_close($p);
        }
        if (self::$work === '' || !str_starts_with(self::$work, sys_get_temp_dir() . '/sb_wps_')) return;
        shell_exec('rm -rf -- ' . escapeshellarg(self::$work));
    }

    public function testTruncatedPosterWriteAnswers500AndLeavesNoFile(): void
    {
        $body = json_encode(['image_url' => 'http://127.0.0.1:' . self::$imgPort . '/p.png']);
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'content' => $body, 'timeout' => 20,
            'header' => "Content-Type: application/json\r\n", 'ignore_errors' => true]]);
        $resp = (string)file_get_contents('http://127.0.0.1:' . self::$appPort . '/?web_poster_save=1', false, $ctx);
        $status = (int)(preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m) ? $m[1] : 0);

        $this->assertSame(500, $status, $resp);
        $this->assertStringContainsString('cannot save poster', $resp);
        $this->assertSame([], glob(self::$work . '/data/posters/*') ?: [], 'an empty poster file was left behind');
    }
}
