<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Remux over HTTP, through the real download.php (tools/remux-recette/router.php serves it on a throwaway port with
 * its own database and slot files): the mode switch, the keyframe lookup, the start the server refuses to guess, and
 * the ffmpeg child that must die with the client. Needs ffmpeg/ffprobe (fixture), skipped without; never run as root.
 */
#[Group('ffmpeg')]
class RemuxHttpTest extends TestCase
{
    private static string $work = '';
    private static string $syn = '';
    /** @var array<string, array{proc:resource, port:int, work:string}> */
    private static array $servers = [];

    private static function sh(string $cmd): string
    {
        return (string)shell_exec($cmd . ' 2>/dev/null');
    }

    private static function startServer(string $key, ?string $mode, string $pathPrefix = '', ?string $workKey = null): void
    {
        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) self::markTestSkipped('Cannot allocate a local port');
        $port = (int)explode(':', stream_socket_get_name($probe, false))[1];
        fclose($probe);
        $work = self::$work . '/work-' . ($workKey ?? $key);
        if (!is_dir($work)) mkdir($work, 0755, true);
        $env = ['PATH' => $pathPrefix . getenv('PATH'), 'SBR_ROOT' => realpath(__DIR__ . '/..'), 'SBR_WORK' => $work, 'SBR_SYN' => self::$syn, 'HOME' => self::$work];
        if ($mode !== null) $env['SBR_REMUX_MODE'] = $mode;
        if ($key === 'waitshort') $env['SBR_SUB_WAIT'] = '2';
        $cmd = sprintf('exec %s -d display_errors=0 -S 127.0.0.1:%d %s', escapeshellarg(PHP_BINARY), $port, escapeshellarg(realpath(__DIR__ . '/../tools/remux-recette/router.php')));
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, null, $env);
        for ($i = 0; $i < 50; $i++) {
            $fp = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
            if ($fp) { fclose($fp); self::$servers[$key] = ['proc' => $proc, 'port' => $port, 'work' => $work]; return; }
            usleep(100000);
        }
        proc_terminate($proc);
        self::markTestSkipped('php -S did not start');
    }

    public static function setUpBeforeClass(): void
    {
        if (posix_geteuid() === 0) self::markTestSkipped('Never run as root');
        if (!preg_match('/libx264/', self::sh('ffmpeg -hide_banner -encoders')) || self::sh('ffprobe -version') === '') {
            self::markTestSkipped('ffmpeg with libx264 and ffprobe are needed');
        }
        self::$work = sys_get_temp_dir() . '/sb_remuxhttp_' . bin2hex(random_bytes(5));
        self::$syn = self::$work . '/syn';
        mkdir(self::$syn . '/', 0755, true);
        // 20 s, keyframes every 5 s, B-frames, AC3: the nominal case
        self::sh('ffmpeg -nostdin -v error -y -f lavfi -i testsrc2=s=160x90:r=25:d=20 -f lavfi -i "anoisesrc=color=pink:seed=42:amplitude=0.3:sample_rate=48000:duration=20"'
            . ' -c:v libx264 -preset ultrafast -crf 35 -bf 3 -g 125 -keyint_min 125 -sc_threshold 0 -threads 1 -c:a ac3 -b:a 96k ' . escapeshellarg(self::$syn . '/film.mkv'));
        // three text subtitle tracks, for the subtitle pre-cache
        file_put_contents(self::$syn . '/a.srt', "1\n00:00:01,000 --> 00:00:02,000\nUn\n");
        file_put_contents(self::$syn . '/b.srt', "1\n00:00:01,000 --> 00:00:02,000\nDeux\n");
        file_put_contents(self::$syn . '/c.srt', "1\n00:00:01,000 --> 00:00:02,000\nTrois\n");
        self::sh('ffmpeg -nostdin -v error -y -i ' . escapeshellarg(self::$syn . '/film.mkv') . ' -i ' . escapeshellarg(self::$syn . '/a.srt') . ' -i ' . escapeshellarg(self::$syn . '/b.srt') . ' -i ' . escapeshellarg(self::$syn . '/c.srt') . ' -map 0 -map 1 -map 2 -map 3 -c copy ' . escapeshellarg(self::$syn . '/subs.mkv'));
        file_put_contents(self::$syn . '/broken.mkv', 'this is not a matroska file');
        if (!is_file(self::$syn . '/film.mkv')) { self::cleanUp(); self::markTestSkipped('could not build the fixture'); }
        // A fake ffmpeg that never ends (the real ffprobe stays): the only way out is the client leaving.
        mkdir(self::$work . '/fakebin', 0755, true);
        file_put_contents(self::$work . '/fakebin/ffmpeg', "#!/bin/sh\necho \$\$ > " . escapeshellarg(self::$work . '/fake.pid') . "\nexec yes FAKE-STREAM\n");
        chmod(self::$work . '/fakebin/ffmpeg', 0755);
        self::startServer('off', null);
        self::startServer('optin', 'optin');
        self::startServer('on', 'on');
        self::startServer('fake', 'on', self::$work . '/fakebin:');
        // A flaky ffprobe: the keyframe window query fails while the flag file exists, everything else is the real one.
        mkdir(self::$work . '/flakybin', 0755, true);
        $realProbe = trim(self::sh('command -v ffprobe'));
        file_put_contents(self::$work . '/flakybin/ffprobe', "#!/bin/sh\nif [ -e " . escapeshellarg(self::$work . '/flaky.flag') . " ]; then case \"\$*\" in *read_intervals*) exit 1;; esac; fi\nexec " . escapeshellarg($realProbe) . " \"\$@\"\n");
        chmod(self::$work . '/flakybin/ffprobe', 0755);
        self::startServer('flaky', 'on', self::$work . '/flakybin:');
        // ffmpeg that prints a valid-looking WebVTT to stdout and then fails (killed by the timeout, crash...)
        mkdir(self::$work . '/failbin', 0755, true);
        file_put_contents(self::$work . '/failbin/ffmpeg', "#!/bin/sh\nprintf 'WEBVTT\\n\\n00:00:01.000 --> 00:00:02.000\\ncut here\\n'\nexit 124\n");
        chmod(self::$work . '/failbin/ffmpeg', 0755);
        self::startServer('failff', 'on', self::$work . '/failbin:');
        self::startServer('offthenon', 'on', '', 'off');
        self::startServer('waitshort', 'on', '', 'on');   // same work dir as 'on' (same lock files), waits 2 s for a pre-cache   // same database as 'off', mode switched on afterwards
        // SPS without declared reordering, nothing but keyframes in the first second (see RemuxReorderFfmpegTest), and one whose frames are tighter than its header says
        self::sh('python3 ' . escapeshellarg(realpath(__DIR__ . '/../tools/remux-recette/fixtures.py')) . ' ' . escapeshellarg(self::$syn) . ' nobr_24 nobr_fast --dur 20');
        // H.264 in AVI: ffprobe answers, without any usable keyframe time (pts N/A)
        self::sh('ffmpeg -nostdin -v error -y -i ' . escapeshellarg(self::$syn . '/film.mkv') . ' -c:v libx264 -preset ultrafast -bf 0 -an ' . escapeshellarg(self::$syn . '/old.avi'));
    }

    public static function tearDownAfterClass(): void
    {
        self::cleanUp();
    }

    private static function cleanUp(): void
    {
        foreach (self::$servers as $s) {
            if (!is_resource($s['proc'])) continue;
            $st = proc_get_status($s['proc']);
            if ($st['running']) {
                @posix_kill($st['pid'], SIGTERM);
                for ($i = 0; $i < 20 && proc_get_status($s['proc'])['running']; $i++) usleep(50000);
                if (proc_get_status($s['proc'])['running']) @posix_kill($st['pid'], SIGKILL);
            }
            proc_close($s['proc']);
        }
        self::$servers = [];
        if (self::$work !== '' && str_starts_with(self::$work, sys_get_temp_dir() . '/sb_remuxhttp_')) {
            shell_exec('rm -rf -- ' . escapeshellarg(self::$work));
        }
    }

    /** @return array{int, string, array<string,string>} status, body, headers (lower-cased names) */
    private function get(string $server, string $qs, int $maxBytes = 0, float $timeout = 20.0): array
    {
        $port = self::$servers[$server]['port'];
        $fp = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
        $this->assertNotFalse($fp);
        fwrite($fp, "GET /dl/syn?$qs HTTP/1.0\r\nHost: localhost\r\n\r\n");
        stream_set_timeout($fp, (int)ceil($timeout));
        $raw = '';
        $deadline = microtime(true) + $timeout;
        while (!feof($fp) && microtime(true) < $deadline) {
            $chunk = fread($fp, 65536);
            if ($chunk === false || ($chunk === '' && stream_get_meta_data($fp)['timed_out'])) break;
            $raw .= $chunk;
            if ($maxBytes > 0 && strlen($raw) >= $maxBytes) break;
        }
        fclose($fp);
        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        preg_match('#^HTTP/\S+ (\d+)#', $lines[0], $m);
        $headers = [];
        foreach (array_slice($lines, 1) as $l) if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $headers[strtolower(trim($k))] = trim($v); }
        return [(int)($m[1] ?? 0), $body, $headers];
    }

    /** @return array<string,mixed> */
    private function json(string $server, string $qs): array
    {
        [$code, $body] = $this->get($server, $qs);
        $j = json_decode($body, true);
        $this->assertIsArray($j, "JSON expected, got HTTP $code: " . substr($body, 0, 120));
        return $j;
    }

    // ── keyframe lookup ──

    public function testKeyframeRemuxModeReturnsTheRealStart(): void
    {
        $j = $this->json('on', 'p=film.mkv&keyframe=7.3&mode=remux');
        $this->assertTrue($j['ok']);
        $this->assertEqualsWithDelta(5.0, $j['prev'], 0.02, 'GOP of 5 s: the keyframe before 7.3 s');
        $this->assertEqualsWithDelta(10.0, $j['next'], 0.02);
        $this->assertEqualsWithDelta($j['prev'] - $j['delay'], $j['offsetPrev'], 0.0002);
        $this->assertEqualsWithDelta($j['next'] - $j['delay'], $j['offsetNext'], 0.0002);
        $this->assertGreaterThan($j['prev'], $j['ss']);
    }

    public function testKeyframeLegacyContractNoLongerEchoesTheRequest(): void
    {
        $j = $this->json('on', 'p=film.mkv&keyframe=7.3');
        $this->assertTrue($j['ok']);
        $this->assertNotEquals(7.3, $j['pts'], 'the old handler returned the requested time (ffprobe has no -ss)');
        $this->assertEqualsWithDelta(5.0, $j['pts'], 0.02);
    }

    public function testKeyframeUnknownIsNeverGuessed(): void
    {
        $j = $this->json('on', 'p=broken.mkv&keyframe=7.3&mode=remux');
        $this->assertFalse($j['ok']);
        $this->assertArrayNotHasKey('prev', $j);
        $this->assertArrayNotHasKey('pts', $j);
    }

    public function testKeyframeWithAllProbeSlotsBusyIsUnknown(): void
    {
        $held = [];
        for ($i = 1; $i <= PROBE_MAX_CONCURRENT; $i++) {
            $fp = fopen(self::$servers['on']['work'] . "/sharebox_probe_slot_$i.lock", 'w');
            $this->assertTrue(flock($fp, LOCK_EX | LOCK_NB));
            $held[] = $fp;
        }
        try {
            $j = $this->json('on', 'p=film.mkv&keyframe=7.3&mode=remux');
            $this->assertFalse($j['ok']);
            $this->assertSame('busy', $j['reason']);
        } finally {
            foreach ($held as $fp) { flock($fp, LOCK_UN); fclose($fp); }
        }
    }

    public function testKeyframeIsDisabledWhenTheModeIsOff(): void
    {
        foreach (['p=film.mkv&keyframe=7.3&mode=remux', 'p=film.mkv&keyframe=7.3'] as $qs) {
            $j = $this->json('off', $qs);
            $this->assertFalse($j['ok']);
            $this->assertSame('disabled', $j['reason']);
        }
        $log = (string)@file_get_contents(self::$servers['off']['work'] . '/stream.log');
        $this->assertStringNotContainsString('KEYFRAME lookup', $log, 'off must not even run ffprobe');
    }

    public function testProbeRunsTheStartLookupOnlyWhenRemuxIsSwitchedOn(): void
    {
        $off = $this->json('off', 'p=film.mkv&probe=1');
        $this->assertNull($off['videoDelay'], 'mode off: no extra ffprobe, no start info');
        $on = $this->json('optin', 'p=film.mkv&probe=1');
        $this->assertIsNumeric($on['videoDelay']);
    }

    private function cacheRows(string $server): int
    {
        $db = new PDO('sqlite:' . self::$servers[$server]['work'] . '/share.db');
        return (int)$db->query('SELECT count(*) FROM probe_cache')->fetchColumn();
    }

    public function testATransientStartLookupFailureIsNotCachedForTheFile(): void
    {
        touch(self::$work . '/flaky.flag');
        $a = $this->json('flaky', 'p=film.mkv&probe=1');
        $this->assertNull($a['videoDelay'], 'the lookup failed: unknown');
        $this->assertSame(0, $this->cacheRows('flaky'), 'a failed lookup is not written to the probe cache');
        unlink(self::$work . '/flaky.flag');
        $b = $this->json('flaky', 'p=film.mkv&probe=1');
        $this->assertIsNumeric($b['videoDelay'], 'asked again, answered');
        $this->assertSame(1, $this->cacheRows('flaky'));
    }

    public function testAnEntryCachedWhileTheModeWasOffIsCompletedWhenTheModeIsSwitchedOn(): void
    {
        $off = $this->json('off', 'p=film.mkv&probe=1');
        $this->assertNull($off['videoDelay']);
        $this->assertSame(1, $this->cacheRows('off'), 'the off answer is cached');
        $on = $this->json('offthenon', 'p=film.mkv&probe=1');
        $this->assertIsNumeric($on['videoDelay'], 'same database, mode on: the start lookup is done, the stale entry is not served');
    }

    public function testAFileWithNoUsableKeyframeIsCachedAsSuchAndNotProbedAgain(): void
    {
        $a = $this->json('on', 'p=old.avi&probe=1');
        $this->assertSame('h264', $a['videoCodec']);
        $this->assertNull($a['videoDelay'], 'AVI: no keyframe time, the player transcodes');
        $this->assertSame('none', $a['startLookup'], 'ffprobe answered: marked, not a failure');
        $this->json('on', 'p=old.avi&probe=1');
        $log = (string)@file_get_contents(self::$servers['on']['work'] . '/stream.log');
        $this->assertSame(1, preg_match_all('/PROBE ffprobe \| old\.avi/', $log), 'probed once');
        $this->assertSame(1, preg_match_all('/PROBE cache-hit \| old\.avi/', $log), 'then served from the cache');
    }

    private function waitCachedTracks(string $server, int $n, float $timeout = 20.0): int
    {
        $end = microtime(true) + $timeout;
        do {
            $c = (int)(new PDO('sqlite:' . self::$servers[$server]['work'] . '/share.db'))->query('SELECT count(*) FROM subtitle_cache')->fetchColumn();
            if ($c >= $n) return $c;
            usleep(200000);
        } while (microtime(true) < $end);
        return $c;
    }

    public function testProbePrecachesEveryTextTrackAndAServedProbeCompletesAMissingOne(): void
    {
        $this->json('on', 'p=subs.mkv&probe=1');
        $this->assertSame(3, $this->waitCachedTracks('on', 3), 'all three tracks cached in the background after the first probe');
        $db = new PDO('sqlite:' . self::$servers['on']['work'] . '/share.db');
        $this->assertStringContainsString('Deux', (string)$db->query('SELECT vtt FROM subtitle_cache WHERE track = 1')->fetchColumn());
        // the probe is now served from the cache: a track missing from subtitle_cache is fetched again
        $db->exec('DELETE FROM subtitle_cache WHERE track = 2');
        $this->json('on', 'p=subs.mkv&probe=1');
        $this->assertSame(3, $this->waitCachedTracks('on', 3), 'cache-hit probe re-launches the missing track');
        // and the track is served from the table
        [$code, $body] = $this->get('on', 'p=subs.mkv&subtitle=2');
        $this->assertSame(200, $code);
        $this->assertStringContainsString('Trois', $body);
    }

    public function testProbeWithNoprecacheDoesNotReadTheFileForSubtitles(): void
    {
        $db = new PDO('sqlite:' . self::$servers['on']['work'] . '/share.db');
        $this->json('on', 'p=subs.mkv&probe=1');
        $this->waitCachedTracks('on', 3);
        $db->exec('DELETE FROM subtitle_cache');
        $this->json('on', 'p=subs.mkv&probe=1&noprecache=1');   // the preload of the next episode
        usleep(1500000);
        $this->assertSame(0, (int)$db->query('SELECT count(*) FROM subtitle_cache')->fetchColumn());
        $this->json('on', 'p=subs.mkv&probe=1');                 // the real opening does
        $this->assertSame(3, $this->waitCachedTracks('on', 3));
    }

    public function testTruncatedOnDemandSubtitleIsNotCached(): void
    {
        [$code, $body] = $this->get('failff', 'p=subs.mkv&subtitle=0');
        $this->assertSame(500, $code, 'a failed extraction is an error, not a (truncated) subtitle');
        $this->assertStringNotContainsString('cut here', $body);
        $this->assertSame(0, (int)(new PDO('sqlite:' . self::$servers['failff']['work'] . '/share.db'))->query('SELECT count(*) FROM subtitle_cache')->fetchColumn(), 'ffmpeg failed (timeout 124): nothing cached');
        $this->get('failff', 'p=subs.mkv&subtitle=0');
        $this->assertSame(2, preg_match_all('/SUBTITLE extract \| track=0/', (string)@file_get_contents(self::$servers['failff']['work'] . '/stream.log')), 'asked again, not served from a cache');
    }

    public function testSubtitleRequestDuringAPrecacheAnswers503NotASecondFullRead(): void
    {
        $lock = self::$servers['on']['work'] . '/sharebox_subprecache_' . md5(realpath(self::$syn . '/film.mkv')) . '.lock';
        $fp = fopen($lock, 'c');
        $this->assertTrue(flock($fp, LOCK_EX | LOCK_NB));
        try {
            $t0 = microtime(true);
            [$code, , $h] = $this->get('waitshort', 'p=film.mkv&subtitle=0', 0, 30);
            $this->assertSame(503, $code, 'the pre-cache still holds the file: ask again later');
            $this->assertArrayHasKey('retry-after', $h);
            $this->assertLessThan(15, microtime(true) - $t0);
            $log = (string)@file_get_contents(self::$servers['waitshort']['work'] . '/stream.log');
            $this->assertStringNotContainsString('SUBTITLE extract', $log, 'no second full read while the pre-cache runs');
        } finally { flock($fp, LOCK_UN); fclose($fp); }
    }

    public function testPrecacheStopKeepsTheNextProbeFromStartingOne(): void
    {
        $f = self::$syn . '/dlstop.mkv';
        copy(self::$syn . '/subs.mkv', $f);
        $work = self::$servers['on']['work'];
        $marker = $work . '/sharebox_subprecache_' . md5(realpath($f)) . '.lock.cancel';
        $started = fn(): int => (int)preg_match_all('/SUBTITLE bg-precache \| tracks=[\d,]+ \| dlstop\.mkv/', (string)@file_get_contents($work . '/stream.log'));
        [$code, $body] = $this->get('on', 'p=dlstop.mkv&precache_stop=1');
        $this->assertSame(204, $code);
        $this->assertSame('', $body);
        $this->assertFileExists($marker);
        $this->assertSame(200, $this->get('on', 'p=dlstop.mkv&probe=1')[0]);
        $this->assertSame(0, $started(), 'the click on Télécharger wins over the probe');
        touch($marker, time() - 3600);
        $this->assertSame(200, $this->get('on', 'p=dlstop.mkv&probe=1')[0]);
        $this->assertSame(1, $started(), 'a later opening pre-caches again');
        @unlink($f);
    }

    public function testHugeFileSubtitleIsNeverExtractedOnDemand(): void
    {
        $big = self::$syn . '/huge.mkv';
        $fp = fopen($big, 'w'); ftruncate($fp, 12 * 1024 ** 3); fclose($fp);   // sparse, 12 GB
        $work = self::$servers['waitshort']['work'];
        // Only a text track the probe knows is pre-cached: the probe of a file this big cannot be run here, so it is written.
        $this->assertSame(404, $this->get('waitshort', 'p=huge.mkv&subtitle=0', 0, 30)[0], 'no probe, no pre-cache');
        $db = new PDO('sqlite:' . $work . '/share.db');
        $db->prepare('INSERT OR REPLACE INTO probe_cache (path, mtime, result) VALUES (?, ?, ?)')
            ->execute([realpath($big), filemtime($big), json_encode(['subtitles' => [['index' => 0, 'type' => 'text', 'codec' => 'subrip']]])]);
        [$code, , $h] = $this->get('waitshort', 'p=huge.mkv&subtitle=0', 0, 30);
        $this->assertSame(503, $code, 'the pre-cache is asked for, the player waits');
        $this->assertArrayHasKey('retry-after', $h);
        $log = (string)@file_get_contents($work . '/stream.log');
        $this->assertStringNotContainsString('SUBTITLE extract', $log, 'no 120 s ffmpeg that would cut the track');
        $this->assertStringContainsString('SUBTITLE bg-precache', $log, 'pre-cache started from the subtitle request');
        // the worker fails on this empty file: the failure is remembered, the answer becomes a clear error (no endless respawn)
        $code = 0;
        for ($i = 0; $i < 40 && $code !== 500; $i++) { usleep(250000); [$code] = $this->get('waitshort', 'p=huge.mkv&subtitle=0', 0, 30); }
        $this->assertSame(500, $code);
        @unlink($big);
    }

    public function testStaleProbeCacheIsReclassifiedOnAHit(): void
    {
        $f = realpath(self::$syn . '/film.mkv');
        $db = new PDO('sqlite:' . self::$servers['on']['work'] . '/share.db');
        $this->json('on', 'p=film.mkv&probe=1');   // real entry (cache written)
        $row = $db->prepare('SELECT result FROM probe_cache WHERE path = ?'); $row->execute([$f]);
        $d = json_decode((string)$row->fetchColumn(), true);
        $d['subtitles'] = [['index' => 0, 'stream' => 9, 'codec' => null, 'lang' => 'fre', 'label' => 'FRE — WebVTT', 'type' => 'text']];
        $db->prepare('UPDATE probe_cache SET result = ? WHERE path = ?')->execute([json_encode($d), $f]);
        $out = $this->json('on', 'p=film.mkv&probe=1&noprecache=1');
        $this->assertSame('unknown', $out['subtitles'][0]['type']);
        $this->assertStringContainsString('non pris en charge', $out['subtitles'][0]['label']);
    }

    public function testProbeDoesNotRespawnAPrecacheThatJustFailed(): void
    {
        $work = self::$servers['on']['work'];
        $db = new PDO('sqlite:' . $work . '/share.db');
        $this->json('on', 'p=subs.mkv&probe=1');
        $this->waitCachedTracks('on', 3);
        $db->exec('DELETE FROM subtitle_cache');
        usleep(2500000);   // the previous worker is gone, its lock file is old
        $marker = $work . '/sharebox_subprecache_' . md5(realpath(self::$syn . '/subs.mkv')) . '.lock.failed';
        touch($marker);
        $before = substr_count((string)@file_get_contents($work . '/stream.log'), 'SUBTITLE bg-precache');
        $this->json('on', 'p=subs.mkv&probe=1');
        usleep(1500000);
        $this->assertSame($before, substr_count((string)@file_get_contents($work . '/stream.log'), 'SUBTITLE bg-precache'), 'failed a moment ago: no new full read');
        $this->assertSame(0, (int)$db->query('SELECT count(*) FROM subtitle_cache')->fetchColumn());
        unlink($marker);
        $this->json('on', 'p=subs.mkv&probe=1');   // marker gone: the pre-cache starts again
        $this->assertSame(3, $this->waitCachedTracks('on', 3));
    }

    public function testNonFiniteStartIsTakenAsNoStartAndHugeOneIsBounded(): void
    {
        // 1e999 is INF for PHP: no start at all (the stream begins at the beginning), never INF in a command line.
        [$code, $body] = $this->get('on', 'p=film.mkv&stream=remux&audio=0&start=1e999', 0, 30);
        $this->assertSame(200, $code);
        $f = self::$work . '/inf.mp4';
        file_put_contents($f, $body);
        $info = json_decode(self::sh('ffprobe -v error -show_entries format=duration -of json ' . escapeshellarg($f)), true);
        $this->assertEqualsWithDelta(20.0, (float)$info['format']['duration'], 0.5, 'whole file: started at 0');
        // a huge but finite one is bounded to a day before it reaches ffprobe
        $this->get('on', 'p=film.mkv&stream=remux&audio=0&start=99999999', 4096, 15);
        $log = (string)@file_get_contents(self::$servers['on']['work'] . '/stream.log');
        $this->assertStringNotContainsString('INF', $log);
        $this->assertStringContainsString('start=86400', $log);
    }

    // ── mode switch ──

    public function testOffRefusesRemuxOnTheServer(): void
    {
        [$code, $body] = $this->get('off', 'p=film.mkv&stream=remux&audio=0');
        $this->assertSame(403, $code);
        $this->assertSame('remux_disabled', json_decode($body, true)['error'] ?? null);
        $log = (string)@file_get_contents(self::$servers['off']['work'] . '/stream.log');
        $this->assertStringNotContainsString('REMUX start', $log, 'a refused request must not start anything');
    }

    public function testOptinAndOnServeRemux(): void
    {
        foreach (['optin', 'on'] as $srv) {
            [$code, $body, $h] = $this->get($srv, 'p=film.mkv&stream=remux&audio=0', 0, 30);
            $this->assertSame(200, $code, $srv);
            $this->assertSame('video/mp4', $h['content-type'] ?? '');
            $this->assertStringContainsString('ftyp', substr($body, 0, 64), 'fragmented MP4 body');
        }
    }

    public function testRemuxFromAKeyframeStartsOnIt(): void
    {
        [$code, $body] = $this->get('on', 'p=film.mkv&stream=remux&audio=0&start=5.005', 0, 30);
        $this->assertSame(200, $code);
        $f = self::$work . '/from5.mp4';
        file_put_contents($f, $body);
        $j = json_decode(self::sh('ffprobe -v error -select_streams v:0 -read_intervals %+#1 -show_entries packet=pts_time,flags -of json ' . escapeshellarg($f)), true);
        $this->assertStringContainsString('K', $j['packets'][0]['flags'] ?? '', 'the stream begins on a keyframe');
        $info = json_decode(self::sh('ffprobe -v error -show_entries format=duration -of json ' . escapeshellarg($f)), true);
        $this->assertEqualsWithDelta(15.0, (float)$info['format']['duration'], 0.3, '20 s file started at 5 s');
    }

    public function testUnknownStartIs503NotAGuess(): void
    {
        [$code, $body] = $this->get('on', 'p=broken.mkv&stream=remux&audio=0&start=5', 0, 15);
        $this->assertSame(503, $code);
        $this->assertSame('remux_start_unknown', json_decode($body, true)['error'] ?? null);
    }

    // ── reordering the container does not declare ──

    /** @return array{glued:int, holes:int, frames:int} intervals between the frames of a served stream (edges left out) */
    private function oracleOf(string $body, string $name): array
    {
        $f = self::$work . '/' . $name . '.mp4';
        file_put_contents($f, $body);
        $j = json_decode(self::sh('ffprobe -v error -select_streams v:0 -show_entries packet=pts_time -of json ' . escapeshellarg($f)), true);
        $pts = array_map(fn($p) => (float)$p['pts_time'], array_filter($j['packets'] ?? [], fn($p) => isset($p['pts_time'])));
        sort($pts);
        $d = [];
        for ($i = 1; $i < count($pts); $i++) $d[] = $pts[$i] - $pts[$i - 1];
        $d = array_slice($d, 1, max(0, count($d) - 17));
        return ['glued' => count(array_filter($d, fn($x) => $x < 0.25 / 24)), 'holes' => count(array_filter($d, fn($x) => $x > 1.5 / 24)), 'frames' => count($pts)];
    }

    private function needNobrFixtures(): void
    {
        if (is_file(self::$syn . '/nobr_24.mkv')) return;
        if (trim(self::sh('command -v python3')) === '') $this->markTestSkipped('python3 needed for the nobr fixtures');
        $this->fail('the nobr fixtures were not generated: run tools/remux-recette/fixtures.py by hand to see why');
    }

    public function testKeyframeAndStreamAnnounceAndServeTheSameDelayOnAnUndeclaredReordering(): void
    {
        $this->needNobrFixtures();
        $k = $this->json('on', 'p=nobr_24.mkv&keyframe=7.3&mode=remux');
        $this->assertTrue($k['ok']);
        $this->assertSame('fix', $k['reorder']);
        $this->assertSame(0.167, $k['delay'], 'four frames at 24 i/s, not the 9 of the level');
        $this->assertSame(208, $k['dtsShift']);
        [$code, $body] = $this->get('on', 'p=nobr_24.mkv&stream=remux&audio=0&start=' . $k['prev'], 0, 40);
        $this->assertSame(200, $code);
        $o = $this->oracleOf($body, 'reorder_k');
        $this->assertSame(0, $o['glued'], 'no glued frame: ' . json_encode($o));
        $this->assertSame(0, $o['holes']);
        $log = (string)@file_get_contents(self::$servers['on']['work'] . '/stream.log');
        $this->assertStringContainsString('delay=0.167', $log);
    }

    public function testStreamFromTheBeginningOfAnUndeclaredReorderingIsRepairedToo(): void
    {
        $this->needNobrFixtures();
        [$code, $body] = $this->get('on', 'p=nobr_24.mkv&stream=remux&audio=0', 0, 40);
        $this->assertSame(200, $code);
        $o = $this->oracleOf($body, 'reorder_0');
        $this->assertSame(0, $o['glued'], 'no glued frame from 0: ' . json_encode($o));
        $this->assertSame(0, $o['holes']);
        $f = self::$work . '/reorder_0.mp4';
        $ap = json_decode(self::sh('ffprobe -v error -select_streams a:0 -read_intervals %+#3 -show_entries packet=pts_time -of json ' . escapeshellarg($f)), true)['packets'] ?? [];
        $this->assertLessThan(0.05, (float)$ap[1]['pts_time'] - (float)$ap[0]['pts_time'], 'no hole at the head of the sound');
        $this->assertLessThan(0.05, (float)$ap[0]['pts_time'], 'the sound starts with the stream');
    }

    public function testAnUnguaranteedRepairIsAnUnknownStartNotAGuess(): void
    {
        $this->needNobrFixtures();
        $this->assertFalse($this->json('on', 'p=nobr_fast.mkv&keyframe=7.3&mode=remux')['ok']);
        foreach (['&start=7.3', ''] as $q) {
            [$code, $body] = $this->get('on', 'p=nobr_fast.mkv&stream=remux&audio=0' . $q, 0, 15);
            $this->assertSame(503, $code, "start '$q'");
            $this->assertSame('remux_start_unknown', json_decode($body, true)['error'] ?? null);
        }
        $log = (string)@file_get_contents(self::$servers['on']['work'] . '/stream.log');
        $this->assertMatchesRegularExpression('/REMUX reorder refused \| reason=\S+ \| nobr_fast\.mkv/', $log);
        $p = $this->json('on', 'p=nobr_fast.mkv&probe=1');
        $this->assertNull($p['videoDelay'], 'the player does not remux this file');
        $this->assertSame('refused', $p['startLookup']);
    }

    public function testProbeAnnouncesTheRepairedDelayAndOlderCacheEntriesAreReadAgain(): void
    {
        $this->needNobrFixtures();
        $p = $this->json('on', 'p=nobr_24.mkv&probe=1');
        $this->assertSame(0.167, $p['videoDelay']);
        $this->assertSame(2, $p['remuxRev']);
        $this->assertSame('fix', $p['reorder']);
        $this->assertSame(208, $p['dtsShift']);
        // an entry written before this change (no remuxRev, delay 0): it would keep the file 167 ms out of sync
        $db = new PDO('sqlite:' . self::$servers['on']['work'] . '/share.db');
        $old = $p;
        unset($old['remuxRev'], $old['reorder'], $old['dtsShift']);
        $old['videoDelay'] = 0.0;
        $db->prepare('UPDATE probe_cache SET result = ? WHERE path LIKE ?')->execute([json_encode($old), '%/nobr_24.mkv']);
        $again = $this->json('on', 'p=nobr_24.mkv&probe=1');
        $this->assertSame(0.167, $again['videoDelay'], 'the stale entry is not served');
        $this->assertSame(2, $again['remuxRev']);
    }

    public function testStreamFromTheBeginningWhenTheLookupFailsIsAnUnknownStartNotTheOldCommand(): void
    {
        $this->needNobrFixtures();
        // No cache entry and ffprobe does not answer: the file may be an undeclared reordering, which the old command would
        // serve 458 ms late with a hole in the sound. Unknown = 503, the player transcodes.
        touch(self::$work . '/flaky.flag');
        try {
            [$code, $body] = $this->get('flaky', 'p=nobr_24.mkv&stream=remux&audio=0', 0, 15);
        } finally { unlink(self::$work . '/flaky.flag'); }
        $this->assertSame(503, $code);
        $this->assertSame('remux_start_unknown', json_decode($body, true)['error'] ?? null);
    }

    // ── client leaves ──

    public function testFfmpegDiesWhenTheClientLeavesAfterASeek(): void
    {
        $pidFile = self::$work . '/fake.pid';
        @unlink($pidFile);
        $port = self::$servers['fake']['port'];
        $fp = stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 5);
        fwrite($fp, "GET /dl/syn?p=film.mkv&stream=remux&audio=0&start=7.3 HTTP/1.0\r\nHost: localhost\r\n\r\n");
        $got = '';
        $deadline = microtime(true) + 15;
        while (strlen($got) < 200000 && microtime(true) < $deadline) { $c = fread($fp, 65536); if ($c === false || $c === '') break; $got .= $c; }
        $this->assertGreaterThan(1000, strlen($got), 'the fake stream flows');
        $pid = (int)@file_get_contents($pidFile);
        $this->assertGreaterThan(1, $pid, 'fake ffmpeg started');
        fclose($fp);                                   // the client leaves
        $dead = false;
        for ($i = 0; $i < 100; $i++) {                 // 5 s
            usleep(50000);
            $stat = @file_get_contents("/proc/$pid/stat");
            if ($stat === false || preg_match('/^\d+ \(.*\) Z /', $stat)) { $dead = true; break; }
        }
        if (!$dead) @posix_kill($pid, SIGKILL);
        $this->assertTrue($dead, 'ffmpeg must be gone within 5 s of the client leaving');
    }
}
