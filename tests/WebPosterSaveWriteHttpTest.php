<?php

use PHPUnit\Framework\TestCase;

/**
 * imagejpeg() answers true on a write cut short by a full disk or a size limit, so
 * web_poster_save used to report success and hand out the URL of an empty or partial poster.
 * Each app server runs under a file size limit (SIGXFSZ ignored), the same silent truncation
 * as a full disk: 0 bytes, then 2 KB. The image comes from a second local server.
 */
class WebPosterSaveWriteHttpTest extends TestCase
{
    /** @var resource|null */
    private static $imgProc = null;
    /** @var array<int, resource> size limit in 512-byte blocks => app server */
    private static array $appProcs = [];
    /** @var array<int, int> size limit in 512-byte blocks => port */
    private static array $appPorts = [];
    private static int $imgPort = 0;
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
        if (is_resource($proc)) { proc_terminate($proc, SIGKILL); proc_close($proc); }
        return null;
    }

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('imagecreatefromstring')) {
            self::markTestSkipped('PHP gd extension missing');
        }
        self::$work = sys_get_temp_dir() . '/sb_wps_' . bin2hex(random_bytes(6));
        mkdir(self::$work . '/data', 0755, true);
        // Noise, so the JPEG is well over the 2 KB limit and gets cut, not refused.
        $src = imagecreatetruecolor(400, 600);
        for ($y = 0; $y < 600; $y++) {
            for ($x = 0; $x < 400; $x++) imagesetpixel($src, $x, $y, random_int(0, 0xFFFFFF));
        }
        ob_start();
        imagepng($src);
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
        if (!self::$imgPort) {
            self::cleanUp();
            self::markTestSkipped('Cannot allocate a local port');
        }
        self::$imgProc = self::serve(self::$imgPort, self::$work . '/img.php');
        foreach ([0, 4] as $blocks) {
            $port = self::freePort();
            // The shell ignores SIGXFSZ, so the write fails instead of killing PHP.
            $proc = (self::$imgProc === null || !$port) ? null
                : self::serve($port, self::$work . '/app.php', "trap '' XFSZ; ulimit -f $blocks; ");
            if ($proc === null) {
                self::cleanUp();
                self::markTestSkipped('php -S did not start');
            }
            self::$appProcs[$blocks] = $proc;
            self::$appPorts[$blocks] = $port;
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::cleanUp();
    }

    private static function cleanUp(): void
    {
        foreach ([...self::$appProcs, self::$imgProc] as $p) {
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

    /** @return array<string, array{int}> */
    public static function sizeLimits(): array
    {
        return ['nothing written' => [0], 'cut after 2 KB' => [4]];
    }

    /** @dataProvider sizeLimits */
    public function testTruncatedPosterWriteAnswers500AndLeavesNoFile(int $blocks): void
    {
        $body = json_encode(['image_url' => 'http://127.0.0.1:' . self::$imgPort . '/p.png']);
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'content' => $body, 'timeout' => 20,
            'header' => "Content-Type: application/json\r\n", 'ignore_errors' => true]]);
        $resp = (string)file_get_contents('http://127.0.0.1:' . self::$appPorts[$blocks] . '/?web_poster_save=1', false, $ctx);
        $status = (int)(preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m) ? $m[1] : 0);

        $this->assertSame(500, $status, $resp);
        $this->assertStringContainsString('cannot save poster', $resp);
        $this->assertSame([], glob(self::$work . '/data/posters/*') ?: [], 'an empty poster file was left behind');
    }
}
