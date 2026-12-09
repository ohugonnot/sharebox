<?php

require_once __DIR__ . '/ComicFixtures.php';
require_once __DIR__ . '/../api/active_torrents.php';

/**
 * Two real rTorrent daemons on loopback, a seeder and a leecher, found through a tiny PHP tracker.
 * The leecher is throttled so a transfer is still running while a test reads it.
 */
final class RtorrentSwarm
{
    public const NAME = 'Film & Co [2024].mkv';
    private const SIZE = 64 * 1048576;
    private const PIECE = 262144;

    public string $seederSock = '';
    public string $leecherSock = '';
    private string $dir = '';
    /** @var list<resource> */
    private array $procs = [];

    public static function start(): ?self
    {
        $binary = trim((string)shell_exec('command -v rtorrent'));
        if ($binary === '') return null;
        $swarm = new self();
        try {
            $swarm->boot($binary);
        } catch (\Throwable $e) {
            $swarm->stop();
            throw $e;
        }
        return $swarm;
    }

    private function boot(string $binary): void
    {
        $this->dir = sys_get_temp_dir() . '/sb_swarm_' . bin2hex(random_bytes(6));
        foreach (['seed', 'leech', 'seed-session', 'leech-session'] as $sub) mkdir("$this->dir/$sub", 0755, true);

        $chunk = random_bytes(1048576);
        $payload = fopen("$this->dir/seed/" . self::NAME, 'wb');
        for ($i = 0; $i < self::SIZE / 1048576; $i++) fwrite($payload, $chunk);
        fclose($payload);
        $pieces = '';
        foreach (str_split($chunk, self::PIECE) as $piece) $pieces .= sha1($piece, true);
        $pieces = str_repeat($pieces, self::SIZE / 1048576);

        $trackerPort = self::freePort();
        file_put_contents("$this->dir/tracker.php", <<<'PHP'
        <?php
        // Hands every announcing peer the others on 127.0.0.1, compact form.
        parse_str($_SERVER['QUERY_STRING'] ?? '', $q);
        $file = __DIR__ . '/peers.json';
        $peers = json_decode((string)@file_get_contents($file), true) ?: [];
        $peers[bin2hex($q['peer_id'] ?? '')] = (int)($q['port'] ?? 0);
        file_put_contents($file, json_encode($peers));
        $compact = '';
        foreach ($peers as $id => $port) {
            if ($id !== bin2hex($q['peer_id'] ?? '')) $compact .= pack('Nn', ip2long('127.0.0.1'), $port);
        }
        echo 'd8:intervali2e12:min intervali1e5:peers' . strlen($compact) . ':' . $compact . 'e';
        PHP);
        $this->spawn([PHP_BINARY, '-S', "127.0.0.1:$trackerPort", "$this->dir/tracker.php"]);

        $info = 'd6:lengthi' . self::SIZE . 'e4:name' . strlen(self::NAME) . ':' . self::NAME
            . '12:piece lengthi' . self::PIECE . 'e6:pieces' . strlen($pieces) . ':' . $pieces . 'e';
        $announce = "http://127.0.0.1:$trackerPort/announce";
        file_put_contents("$this->dir/payload.torrent", 'd8:announce' . strlen($announce) . ':' . $announce . '4:info' . $info . 'e');

        $this->seederSock = $this->daemon($binary, 'seed', '');
        $this->leecherSock = $this->daemon($binary, 'leech', 'throttle.global_down.max_rate.set_kb = 1024');
        foreach ([$this->seederSock, $this->leecherSock] as $sock) {
            $reply = rtorrent_scgi_call($sock, '<?xml version="1.0"?><methodCall><methodName>load.start</methodName><params>'
                . '<param><value><string></string></value></param>'
                . '<param><value><string>' . htmlspecialchars("$this->dir/payload.torrent", ENT_XML1) . '</string></value></param>'
                . '</params></methodCall>');
            if ($reply === null || str_contains($reply, '<fault>')) throw new \RuntimeException("load.start failed: $reply");
        }
    }

    private function daemon(string $binary, string $role, string $extra): string
    {
        $sock = "$this->dir/$role.sock";
        $port = self::freePort();
        file_put_contents("$this->dir/$role.rc", implode("\n", [
            'system.daemon.set = true',
            "session.path.set = $this->dir/$role-session",
            "directory.default.set = $this->dir/$role",
            "network.scgi.open_local = $sock",
            "network.port_range.set = $port-$port",
            'network.port_random.set = no',
            'dht.mode.set = disable',
            'protocol.pex.set = no',
            'trackers.use_udp.set = no',
            $extra,
        ]) . "\n");
        $this->spawn([$binary, '-n', '-o', "import=$this->dir/$role.rc"], ['HOME' => $this->dir, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin']);
        for ($i = 0; $i < 100 && !file_exists($sock); $i++) usleep(50000);
        if (!file_exists($sock)) throw new \RuntimeException("rTorrent $role did not open $sock");
        return $sock;
    }

    /** @param list<string> $command @param array<string,string>|null $env */
    private function spawn(array $command, ?array $env = null): void
    {
        $null = ['file', '/dev/null', 'a'];
        $proc = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $null, 2 => $null], $pipes, $this->dir, $env);
        if ($proc === false) throw new \RuntimeException('cannot start ' . $command[0]);
        $this->procs[] = $proc;
    }

    public static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        return $port;
    }

    /** Polls until $probe returns a non-null value, or gives up after $seconds. */
    public static function waitFor(callable $probe, float $seconds): mixed
    {
        $deadline = microtime(true) + $seconds;
        do {
            $value = $probe();
            if ($value !== null) return $value;
            usleep(250000);
        } while (microtime(true) < $deadline);
        return null;
    }

    public function stop(): void
    {
        foreach ($this->procs as $proc) {
            proc_terminate($proc);
            for ($i = 0; $i < 40 && proc_get_status($proc)['running']; $i++) usleep(50000);
            if (proc_get_status($proc)['running']) proc_terminate($proc, SIGKILL);
            proc_close($proc);
        }
        $this->procs = [];
        if ($this->dir !== '') ComicFixtures::rmrf($this->dir);
    }
}
