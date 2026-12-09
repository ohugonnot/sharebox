<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AppHttpHarness.php';

/** Real admin.php behind php -S: the live log of the TMDB scan, polled the way the admin page does. */
class TmdbScanLogHttpTest extends TestCase
{
    private static ?AppHttpHarness $app = null;
    /** @var resource[] */
    private array $helpers = [];
    private string $fakePhpDir = '';

    public static function setUpBeforeClass(): void
    {
        self::$app = AppHttpHarness::start();
        if (self::$app === null) self::markTestSkipped('php -S did not start');
    }

    public static function tearDownAfterClass(): void
    {
        self::$app?->stop();
    }

    protected function setUp(): void
    {
        $db = self::$app->db();
        $db->exec('DELETE FROM users');
        self::$app->setConfig('');
        self::$app->addUser('boss', 'boss-pass', 'admin');
        foreach (['tmdb-worker.log', 'sharebox_tmdb_cron.lock'] as $name) @unlink(self::$app->work . "/$name");
    }

    protected function tearDown(): void
    {
        foreach ($this->helpers as $helper) {
            proc_terminate($helper, 9);
            proc_close($helper);
        }
        $this->helpers = [];
        if ($this->fakePhpDir !== '') {
            ComicFixtures::rmrf($this->fakePhpDir);
            $this->fakePhpDir = '';
        }
    }

    private function pollLog(string $cookie, int $offset, int $pid = 0): array
    {
        $r = self::$app->request('GET', "/admin.php?action=tmdb_scan_log&offset=$offset&pid=$pid", ['Cookie' => $cookie]);
        return json_decode($r['body'], true);
    }

    /** @return int pid of a live process whose command line is `sh -c <script> <marker>` */
    private function startHelper(string $script, string $marker): int
    {
        $helper = proc_open(['sh', '-c', $script, $marker], [], $pipes);
        $this->helpers[] = $helper;
        $pid = proc_get_status($helper)['pid'];
        // The command line is empty until the child has exec'd sh.
        for ($i = 0; $i < 100 && !str_contains((string)@file_get_contents("/proc/$pid/cmdline"), $marker); $i++) usleep(10000);
        return $pid;
    }

    public function testLogIsFollowedWhileTheWorkerHasNotTakenTheLockYet(): void
    {
        // Outside the app's work dir: /dev/shm is mounted noexec in some containers.
        $this->fakePhpDir = sys_get_temp_dir() . '/sb_fakephp_' . bin2hex(random_bytes(6));
        mkdir($this->fakePhpDir);
        $fakePhp = $this->fakePhpDir . '/fake-php';
        // Starts like the real worker: alive, no lock file, its output comes later.
        file_put_contents($fakePhp, "#!/bin/sh\nsleep 2\necho \"fake worker line\"\n");
        chmod($fakePhp, 0755);
        self::$app->setConfig('define("PHP_CLI_BINARY", ' . var_export($fakePhp, true) . ');');
        $cookie = self::$app->login('boss', 'boss-pass');
        $started = json_decode(self::$app->postJson('/admin.php?action=tmdb_scan', ['csrf_token' => self::$app->csrf($cookie)], $cookie)['body'], true);
        $this->assertTrue($started['ok'] ?? false, 'tmdb_scan did not start');
        $pid = $started['pid'];

        $page = $this->pollLog($cookie, 0, $pid);
        $this->assertFalse($page['done'], 'the first poll must not stop while the worker is alive');

        $shown = $page['lines'];
        $offset = $page['next_offset'];
        for ($i = 0; $i < 100 && !$page['done']; $i++) {
            usleep(100000);
            $page = $this->pollLog($cookie, $offset, $pid);
            $shown = array_merge($shown, $page['lines']);
            $offset = $page['next_offset'];
        }
        $this->assertTrue($page['done'], 'the log never reported the end of the worker');
        $this->assertContains('fake worker line', $shown);
    }

    public function testLinesWrittenJustBeforeTheWorkerExitsAreShown(): void
    {
        if (!function_exists('posix_mkfifo')) $this->markTestSkipped('posix_mkfifo missing');
        $work = self::$app->work;
        $lock = "$work/sharebox_tmdb_cron.lock";
        $log = "$work/tmdb-worker.log";
        file_put_contents($log, "first line\n");
        $this->assertTrue(posix_mkfifo($lock, 0600));
        // Opening the FIFO blocks until admin.php reads the lock, so "last line" lands after the log
        // was read in the old order. 999999999 is above pid_max: that worker is never alive.
        $this->helpers[] = proc_open(
            ['sh', '-c', 'exec 3>"$1"; echo "last line" >> "$2"; echo 999999999 >&3', 'sh', $lock, $log],
            [], $pipes
        );
        $cookie = self::$app->login('boss', 'boss-pass');

        $page = $this->pollLog($cookie, 0);

        $this->assertTrue($page['done']);
        $this->assertContains('last line', $page['lines']);
    }

    public function testOnlyAWorkerProcessKeepsTheLogOpen(): void
    {
        $cookie = self::$app->login('boss', 'boss-pass');

        $otherPid = $this->startHelper('sleep 5; true', 'not-the-one');
        $this->assertTrue($this->pollLog($cookie, 0, $otherPid)['done'], 'a live process that is not a worker must not count');
        $this->assertTrue($this->pollLog($cookie, 0, 1)['done'], 'pid 1 must not count');

        $workerPid = $this->startHelper('sleep 5; true', 'tmdb-worker');
        $page = $this->pollLog($cookie, 0, $workerPid);
        $this->assertFalse($page['done'], 'a live worker without a log file yet is not done');
        $this->assertSame([], $page['lines']);
    }
}
