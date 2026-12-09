<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AppHttpHarness.php';
require_once __DIR__ . '/RtorrentSwarm.php';

/**
 * Tests pour active_torrents.php (qBittorrent API, rTorrent SCGI).
 */
class DashboardTorrentsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../api/active_torrents.php';
    }

    // ---------------------------------------- URL vide → listes vides --

    public function testEmptyUrlReturnsEmptyLists(): void
    {
        $result = get_torrents_from_qbittorrent('');

        $this->assertIsArray($result);
        $this->assertSame([], $result['downloads']);
        $this->assertSame([], $result['uploads']);
    }

    public function testEmptyUrlDoesNotThrow(): void
    {
        $this->expectNotToPerformAssertions();
        try {
            get_torrents_from_qbittorrent('');
        } catch (\Throwable $e) {
            $this->fail('get_torrents_from_qbittorrent("") a levé une exception : ' . $e->getMessage());
        }
    }

    // ---------------------------------------- Conversion bytes/s → MB/s --

    public function testRateConversionBytesPerSecToMbs(): void
    {
        // 10 MB/s = 10 * 1 048 576 bytes/s
        $bytesPerSec = 10 * 1048576;
        $mbs         = round($bytesPerSec / 1048576, 2);
        $this->assertSame(10.0, $mbs);
    }

    public function testRateConversionPartialMbs(): void
    {
        // 5 242 880 bytes/s = 5.0 MB/s
        $mbs = round(5242880 / 1048576, 2);
        $this->assertSame(5.0, $mbs);
    }

    // ------------------------------------------ Calcul progression --

    public function testProgressCalculation(): void
    {
        $completed = 75;
        $total     = 100;
        $progress  = round($completed / $total * 100, 1);
        $this->assertSame(75.0, $progress);
    }

    public function testProgressCalculation100Pct(): void
    {
        $progress = round(100 / 100 * 100, 1);
        $this->assertSame(100.0, $progress);
    }

    public function testProgressWithZeroTotalIsZero(): void
    {
        // Défense contre division par zéro
        $total    = 0;
        $progress = $total > 0 ? round(50 / $total * 100, 1) : 0.0;
        $this->assertSame(0.0, $progress);
    }

    // ------------------------------------------ Seuil 50 KB/s --

    public function testThresholdIs50KBs(): void
    {
        // Le seuil dans le code est 51200 bytes/s (50 KB/s)
        $source = file_get_contents(__DIR__ . '/../api/active_torrents.php');
        $this->assertStringContainsString(
            '51200',
            $source,
            'Le seuil d\'affichage doit être 51200 bytes/s (50 KB/s)'
        );
    }

    // ------------------------------------------ rTorrent over SCGI --

    private const RTORRENT_REPLY = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<methodResponse><params><param><value><array><data>'
        . '<value><array><data><value><string>Big &amp; Slow</string></value><value><i8>0</i8></value>'
        . '<value><i8>2097152</i8></value><value><i8>25</i8></value><value><i8>100</i8></value></data></array></value>'
        . '<value><array><data><value><string>Seeding</string></value><value><i8>10485760</i8></value>'
        . '<value><i8>0</i8></value><value><i8>100</i8></value><value><i8>100</i8></value></data></array></value>'
        . '<value><array><data><value><string>Idle</string></value><value><i8>100</i8></value>'
        . '<value><i8>100</i8></value><value><i8>0</i8></value><value><i8>0</i8></value></data></array></value>'
        . '<value><array><data><value><string/></value><value><i8>0</i8></value>'
        . '<value><i8>5242880</i8></value><value><i8>0</i8></value><value><i8>0</i8></value></data></array></value>'
        . '</data></array></value></param></params></methodResponse>';

    private string $scgiDir = '';
    /** @var resource|null */
    private $scgiProc = null;
    private ?RtorrentSwarm $swarm = null;

    protected function tearDown(): void
    {
        $this->swarm?->stop();
        if (is_resource($this->scgiProc)) {
            proc_terminate($this->scgiProc);
            proc_close($this->scgiProc);
        }
        if ($this->scgiDir !== '') ComicFixtures::rmrf($this->scgiDir);
    }

    public function testRtorrentListsActiveTorrentsFromOneMulticall(): void
    {
        $sock = $this->startFakeRtorrent(self::RTORRENT_REPLY);

        $result = get_torrents_from_rtorrent($sock);

        $this->assertSame([
            ['name' => '', 'down_mbs' => 5.0, 'progress' => 0.0],
            ['name' => 'Big & Slow', 'down_mbs' => 2.0, 'progress' => 25.0],
        ], $result['downloads']);
        $this->assertSame([['name' => 'Seeding', 'up_mbs' => 10.0]], $result['uploads']);
        $this->assertArrayNotHasKey('error', $result);

        $request = $this->receivedRequest();
        $body = substr($request, strpos($request, ',') + 1);
        $this->assertStringContainsString("CONTENT_LENGTH\0" . strlen($body) . "\0SCGI\0" . "1\0", $request);
        $this->assertStringContainsString('<methodName>d.multicall2</methodName>', $body);
        foreach (['d.name=', 'd.up.rate=', 'd.down.rate=', 'd.completed_bytes=', 'd.size_bytes='] as $field) {
            $this->assertStringContainsString("<string>$field</string>", $body);
        }
    }

    public function testRealRtorrentSwarmShowsTheRunningTransfer(): void
    {
        $swarm = $this->startSwarm();

        $leecher = RtorrentSwarm::waitFor(function () use ($swarm) {
            $torrents = get_torrents_from_rtorrent($swarm->leecherSock);
            return $torrents['downloads'] === [] ? null : $torrents;
        }, 30);
        $seeder = RtorrentSwarm::waitFor(function () use ($swarm) {
            $torrents = get_torrents_from_rtorrent($swarm->seederSock);
            return $torrents['uploads'] === [] ? null : $torrents;
        }, 30);

        $this->assertNotNull($leecher, 'the leecher never showed a download above 50 KB/s');
        $this->assertArrayNotHasKey('error', $leecher);
        $download = $leecher['downloads'][0];
        $this->assertSame(RtorrentSwarm::NAME, $download['name']);
        $this->assertGreaterThan(0.0, $download['progress']);
        $this->assertLessThan(100.0, $download['progress']);
        // The leecher is capped at 1024 KiB/s.
        $this->assertGreaterThan(0.04, $download['down_mbs']);
        $this->assertLessThan(1.5, $download['down_mbs']);

        $this->assertNotNull($seeder, 'the seeder never showed an upload above 50 KB/s');
        $this->assertSame(RtorrentSwarm::NAME, $seeder['uploads'][0]['name']);
        $this->assertSame([], $seeder['downloads'], 'a complete torrent is not a download');
    }

    public function testRtorrentMissingSocketReportsUnavailable(): void
    {
        $result = get_torrents_from_rtorrent(sys_get_temp_dir() . '/sb_no_such_rtorrent.sock');

        $this->assertSame(['downloads' => [], 'uploads' => [], 'error' => 'rTorrent unavailable'], $result);
    }

    public function testRtorrentFaultReportsInvalidResponse(): void
    {
        $sock = $this->startFakeRtorrent('<?xml version="1.0"?><methodResponse><fault><value><struct>'
            . '<member><name>faultCode</name><value><i4>-506</i4></value></member>'
            . '<member><name>faultString</name><value><string>Method not defined</string></value></member>'
            . '</struct></value></fault></methodResponse>');

        $this->assertSame('invalid response', get_torrents_from_rtorrent($sock)['error'] ?? null);
    }

    public function testRtorrentWithNoTorrentGivesEmptyLists(): void
    {
        $sock = $this->startFakeRtorrent('<?xml version="1.0"?><methodResponse><params><param>'
            . '<value><array><data/></array></value></param></params></methodResponse>');

        $this->assertSame(['downloads' => [], 'uploads' => []], get_torrents_from_rtorrent($sock));
    }

    // The owner's server switched from qBittorrent to rTorrent: the endpoint must follow the socket
    // even when an old QBITTORRENT_URL is still in the config.
    public function testEndpointReadsRtorrentWhenItsSocketExists(): void
    {
        $swarm = $this->startSwarm();
        $sock = $swarm->seederSock;
        $this->assertNotNull(RtorrentSwarm::waitFor(fn() => get_torrents_from_rtorrent($sock)['uploads'] ?: null, 30),
            'the seeder never showed an upload above 50 KB/s');
        $app = AppHttpHarness::start();
        if ($app === null) $this->markTestSkipped('php -S did not start');
        try {
            $app->addUser('boss', 'boss-pass', 'admin');
            $app->setConfig("define('RTORRENT_SOCK', " . var_export($sock, true) . ");\n"
                . "define('QBITTORRENT_URL', 'http://127.0.0.1:9');");

            $response = $app->request('GET', '/api/active_torrents.php', ['Cookie' => $app->login('boss', 'boss-pass')]);
        } finally {
            $app->stop();
        }

        $this->assertSame(200, $response['code']);
        $payload = json_decode($response['body'], true);
        $this->assertArrayNotHasKey('error', $payload);
        $this->assertSame(RtorrentSwarm::NAME, $payload['uploads'][0]['name'] ?? null);
    }

    // rTorrent leaves its socket on disk when it stops: a configured qBittorrent must still answer.
    public function testEndpointFallsBackToQbittorrentWhenRtorrentIsStopped(): void
    {
        $this->scgiDir = sys_get_temp_dir() . '/sb_scgi_' . bin2hex(random_bytes(6));
        mkdir($this->scgiDir);
        $staleSock = $this->scgiDir . '/stopped.sock';
        fclose(stream_socket_server('unix://' . $staleSock));
        $this->assertFileExists($staleSock, 'closing the listener must leave the socket file behind');

        file_put_contents($this->scgiDir . '/qbittorrent.php', <<<'PHP'
        <?php
        if ($_SERVER['REQUEST_URI'] === '/api/v2/auth/login') {
            header('Set-Cookie: SID=fake-sid; HttpOnly; path=/');
            echo 'Ok.';
        } elseif (str_starts_with($_SERVER['REQUEST_URI'], '/api/v2/torrents/info') && ($_COOKIE['SID'] ?? '') === 'fake-sid') {
            echo json_encode([['name' => 'From qBittorrent', 'upspeed' => 3145728, 'dlspeed' => 0, 'progress' => 1]]);
        } else {
            http_response_code(403);
        }
        PHP);
        $port = RtorrentSwarm::freePort();
        $this->scgiProc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $this->scgiDir . '/qbittorrent.php'],
            [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
        $this->assertNotNull(RtorrentSwarm::waitFor(fn() => @fsockopen('127.0.0.1', $port) ?: null, 10), 'fake qBittorrent did not start');

        $app = AppHttpHarness::start();
        if ($app === null) $this->markTestSkipped('php -S did not start');
        // The app server's temp dir is its work dir, where the 5 s answer cache lives.
        $cache = $app->work . '/sb_active_torrents.json';
        try {
            $app->addUser('boss', 'boss-pass', 'admin');
            $cookie = $app->login('boss', 'boss-pass');

            $app->setConfig("define('RTORRENT_SOCK', " . var_export($staleSock, true) . ");");
            $alone = json_decode($app->request('GET', '/api/active_torrents.php', ['Cookie' => $cookie])['body'], true);

            $app->setConfig("define('RTORRENT_SOCK', " . var_export($staleSock, true) . ");\n"
                . "define('QBITTORRENT_URL', 'http://127.0.0.1:$port');");
            @unlink($cache);
            $withQbittorrent = json_decode($app->request('GET', '/api/active_torrents.php', ['Cookie' => $cookie])['body'], true);
        } finally {
            $app->stop();
        }

        $this->assertSame('rTorrent unavailable', $alone['error'] ?? null, 'without QBITTORRENT_URL the rTorrent error stays');
        // JSON turns 3.0 into 3.
        $this->assertEquals([['name' => 'From qBittorrent', 'up_mbs' => 3]], $withQbittorrent['uploads'] ?? null);
        $this->assertArrayNotHasKey('error', $withQbittorrent);
    }

    private function startSwarm(): RtorrentSwarm
    {
        $this->swarm = RtorrentSwarm::start();
        if ($this->swarm === null) $this->markTestSkipped('rtorrent is not installed');
        return $this->swarm;
    }

    private function startFakeRtorrent(string $reply): string
    {
        $this->scgiDir = sys_get_temp_dir() . '/sb_scgi_' . bin2hex(random_bytes(6));
        mkdir($this->scgiDir);
        $sock = $this->scgiDir . '/rt.sock';
        file_put_contents($this->scgiDir . '/reply.xml', $reply);
        // Answers one SCGI request like rTorrent does, and keeps what it received.
        file_put_contents($this->scgiDir . '/server.php', <<<'PHP'
        <?php
        [, $sock, $dir] = $argv;
        $server = stream_socket_server('unix://' . $sock, $errno, $errstr);
        $conn = stream_socket_accept($server, 20);
        $len = '';
        while (($char = fread($conn, 1)) !== ':' && $char !== '' && $char !== false) $len .= $char;
        $headers = '';
        while (strlen($headers) < (int)$len + 1) $headers .= fread($conn, (int)$len + 1 - strlen($headers));
        preg_match('/CONTENT_LENGTH\0(\d+)\0/', $headers, $m);
        $body = '';
        while (strlen($body) < (int)$m[1]) $body .= fread($conn, (int)$m[1] - strlen($body));
        file_put_contents("$dir/request.bin", "$len:$headers$body");
        fwrite($conn, "Status: 200 OK\r\nContent-Type: text/xml\r\n\r\n" . file_get_contents("$dir/reply.xml"));
        fclose($conn);
        PHP);
        $this->scgiProc = proc_open([PHP_BINARY, $this->scgiDir . '/server.php', $sock, $this->scgiDir], [], $pipes);
        for ($i = 0; $i < 60 && !file_exists($sock); $i++) usleep(50000);
        $this->assertFileExists($sock, 'fake rTorrent did not start');
        return $sock;
    }

    private function receivedRequest(): string
    {
        for ($i = 0; $i < 40 && !file_exists($this->scgiDir . '/request.bin'); $i++) usleep(50000);
        return (string)@file_get_contents($this->scgiDir . '/request.bin');
    }
}
