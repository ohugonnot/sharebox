<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../functions.php';

/**
 * Background pre-cache of every text subtitle track of a file in ONE ffmpeg pass (the file is read once, not once per track).
 * The command builder is pure; the worker is run for real on a small synthetic MKV with three text tracks.
 */
class SubtitlePrecacheTest extends TestCase
{
    private string $work = '';

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/sb_subpre_' . bin2hex(random_bytes(5));
        mkdir($this->work, 0755, true);
    }

    protected function tearDown(): void
    {
        if ($this->work !== '' && str_starts_with($this->work, sys_get_temp_dir() . '/sb_subpre_')) shell_exec('rm -rf -- ' . escapeshellarg($this->work));
    }

    public function testCommandReadsTheFileOnceAndMapsEveryTrackToItsOwnOutput(): void
    {
        $cmd = subtitle_precache_cmd("/data/it's a film.mkv", [1, 4, 7], '/tmp/x y', '/tmp/log');
        $this->assertSame(1, substr_count($cmd, ' -i '), 'one input: the file is read once');
        $this->assertStringContainsString("-i '/data/it'\\''s a film.mkv'", $cmd, 'escaped path');
        foreach ([1, 4, 7] as $n) {
            $this->assertStringContainsString("-map 0:s:$n -f webvtt '/tmp/x y/s$n.vtt'", $cmd);
        }
        $this->assertStringStartsWith('timeout ' . SUBTITLE_EXTRACT_TIMEOUT . ' ', $cmd);
        $this->assertStringContainsString('nice -n', $cmd);
        $this->assertStringContainsString('ionice -c', $cmd);
        $this->assertStringContainsString('-nostdin', $cmd);
    }

    public function testTracksAreBoundedAndDeduplicated(): void
    {
        $cmd = subtitle_precache_cmd('/f.mkv', [2, 2, 150, -1, 3], '/t', '/l');
        $this->assertSame(2, substr_count($cmd, '-map 0:s:'));
        $this->assertStringNotContainsString('0:s:150', $cmd);
        $this->assertSame('', subtitle_precache_cmd('/f.mkv', [], '/t', '/l'));
    }

    public function testLockPathIsPerFile(): void
    {
        $this->assertNotSame(subtitle_precache_lock_path('/a.mkv'), subtitle_precache_lock_path('/b.mkv'));
        $this->assertSame(subtitle_precache_lock_path('/a.mkv'), subtitle_precache_lock_path('/a.mkv'));
    }

    private function fixture(): ?string
    {
        if (!preg_match('/libx264/', (string)shell_exec('ffmpeg -hide_banner -encoders 2>/dev/null'))) return null;
        $w = $this->work;
        file_put_contents("$w/a.srt", "1\n00:00:01,000 --> 00:00:02,000\nUn\n\n2\n00:00:03,000 --> 00:00:04,000\nDeux\n");
        file_put_contents("$w/b.srt", "1\n00:00:01,500 --> 00:00:02,500\nBravo\n");
        file_put_contents("$w/c.ass", "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\nStyle: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,1,0,2,10,10,10,1\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Charlie\n");
        $f = "$w/film.mkv";
        shell_exec("ffmpeg -nostdin -v error -y -f lavfi -i testsrc2=s=160x90:r=10:d=6 -i $w/a.srt -i $w/b.srt -i $w/c.ass -map 0:v -map 1 -map 2 -map 3 -c:v libx264 -preset ultrafast -c:s copy " . escapeshellarg($f) . ' 2>/dev/null');
        return is_file($f) ? $f : null;
    }

    private function db(): PDO
    {
        $db = new PDO('sqlite:' . $this->work . '/t.db');
        $db->exec('CREATE TABLE subtitle_cache (path TEXT NOT NULL, track INTEGER NOT NULL, mtime INTEGER NOT NULL, vtt TEXT NOT NULL, PRIMARY KEY (path, track))');
        return $db;
    }

    #[Group('ffmpeg')]
    public function testOnePassCachesEveryTrackAndTheTempDirIsGone(): void
    {
        $f = $this->fixture();
        if ($f === null) $this->markTestSkipped('ffmpeg/libx264 needed');
        $db = $this->db();
        $mtime = filemtime($f);
        $rc = subtitle_precache_run($f, $mtime, [0, 1, 2], $this->work . '/t.db', $this->work . '/lock', '/dev/null');
        $this->assertSame(0, $rc);
        $rows = $db->query('SELECT track, vtt FROM subtitle_cache ORDER BY track')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame([0, 1, 2], array_map('intval', array_keys($rows)));
        $this->assertStringContainsString('Deux', $rows[0]);
        $this->assertStringContainsString('Bravo', $rows[1]);
        $this->assertStringContainsString('Charlie', $rows[2]);
        foreach ($rows as $v) $this->assertStringStartsWith('WEBVTT', trim($v));
        $this->assertSame([], glob(sys_get_temp_dir() . '/sb_subpre_job_*') ?: [], 'private temp dir removed');
        // what is cached is not asked again
        $this->assertSame([], subtitle_precache_missing($db, $f, $mtime, [0, 1, 2]));
        $this->assertSame([1], subtitle_precache_missing($db, $f, $mtime + 1, [1]), 'a changed file (mtime) is not cached');
    }

    #[Group('ffmpeg')]
    public function testTheLockStopsASecondRun(): void
    {
        $f = $this->fixture();
        if ($f === null) $this->markTestSkipped('ffmpeg/libx264 needed');
        $this->db();
        $lock = $this->work . '/lock';
        $fp = fopen($lock, 'c');
        $this->assertTrue(flock($fp, LOCK_EX | LOCK_NB));
        $this->assertTrue(subtitle_precache_running($lock));
        $this->assertSame(3, subtitle_precache_run($f, filemtime($f), [0, 1], $this->work . '/t.db', $lock, '/dev/null'), 'busy: nothing launched');
        $this->assertSame(0, (int)(new PDO('sqlite:' . $this->work . '/t.db'))->query('SELECT count(*) FROM subtitle_cache')->fetchColumn());
        flock($fp, LOCK_UN); fclose($fp); touch($lock, time() - 10);
        $this->assertFalse(subtitle_precache_running($lock));
        $this->assertSame(0, subtitle_precache_run($f, filemtime($f), [0, 1], $this->work . '/t.db', $lock, '/dev/null'));
        $this->assertSame(2, (int)(new PDO('sqlite:' . $this->work . '/t.db'))->query('SELECT count(*) FROM subtitle_cache')->fetchColumn());
    }

    public function testMissingTracksAreTheTextOnesNotYetCached(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO subtitle_cache VALUES ('/f.mkv', 1, 100, 'WEBVTT')");
        $db->exec("INSERT INTO subtitle_cache VALUES ('/f.mkv', 2, 99, 'WEBVTT')");   // stale mtime
        $this->assertSame([0, 2], subtitle_precache_missing($db, '/f.mkv', 100, [0, 1, 2, 200]), 'track 1 cached, track 2 stale, 200 out of bounds');
    }

    public function testWaitIsBoundedAndOnlyWaitsWhileAPrecacheRuns(): void
    {
        $db = $this->db();
        $lock = subtitle_precache_lock_path('/w.mkv');
        // nothing running: no wait at all
        $t0 = microtime(true);
        $this->assertFalse(subtitle_precache_wait($db, '/w.mkv', 1, 100, 5));
        $this->assertLessThan(0.5, microtime(true) - $t0, 'no pre-cache running: the caller extracts at once');
        // running and never delivering: gives up after the bound
        $fp = fopen($lock, 'c');
        $this->assertTrue(flock($fp, LOCK_EX | LOCK_NB));
        $t0 = microtime(true);
        $this->assertFalse(subtitle_precache_wait($db, '/w.mkv', 1, 100, 1));
        $d = microtime(true) - $t0;
        $this->assertGreaterThan(0.9, $d); $this->assertLessThan(2.0, $d);
        // running and the track lands in the table: returns as soon as it is there
        $db->exec("INSERT INTO subtitle_cache VALUES ('/w.mkv', 1, 100, 'WEBVTT')");
        $t0 = microtime(true);
        $this->assertTrue(subtitle_precache_wait($db, '/w.mkv', 1, 100, 10));
        $this->assertLessThan(1.0, microtime(true) - $t0);
        flock($fp, LOCK_UN); fclose($fp); @unlink($lock);
    }

    #[Group('ffmpeg')]
    public function testAnInvalidOutputIsNotCached(): void
    {
        $f = $this->fixture();
        if ($f === null) $this->markTestSkipped('ffmpeg/libx264 needed');
        $db = $this->db();
        // track 9 does not exist: ffmpeg fails as a whole (nothing valid to store), and nothing garbage is cached
        subtitle_precache_run($f, filemtime($f), [9], $this->work . '/t.db', $this->work . '/lock', '/dev/null');
        $this->assertSame(0, (int)$db->query('SELECT count(*) FROM subtitle_cache')->fetchColumn());
    }

    public function testOnlyValidWebvttIsStored(): void
    {
        // a fake ffmpeg: track 0 gets a real WebVTT, track 1 garbage, track 2 nothing at all
        mkdir($this->work . '/bin');
        file_put_contents($this->work . '/bin/ffmpeg', "#!/bin/sh\nfor a in \"\$@\"; do case \"\$a\" in */s0.vtt) printf 'WEBVTT\\n\\n1\\n00:00:01.000 --> 00:00:02.000\\nok\\n' > \"\$a\";; */s1.vtt) echo 'not a vtt' > \"\$a\";; esac; done\n");
        chmod($this->work . '/bin/ffmpeg', 0755);
        $old = (string)getenv('PATH');
        putenv('PATH=' . $this->work . '/bin:' . $old);
        try {
            $db = $this->db();
            subtitle_precache_run('/x.mkv', 5, [0, 1, 2], $this->work . '/t.db', $this->work . '/lock', '/dev/null');
        } finally { putenv('PATH=' . $old); }
        $this->assertSame([0], array_map('intval', $db->query('SELECT track FROM subtitle_cache')->fetchAll(PDO::FETCH_COLUMN)));
    }

    // ── T-review: truncated output, undecodable tracks, pending lock, global bound ──

    /** @param string $body shell code of a fake ffmpeg, args in "$@" */
    private function withFakeFfmpeg(string $body, callable $fn): void
    {
        @mkdir($this->work . '/bin');
        file_put_contents($this->work . '/bin/ffmpeg', "#!/bin/sh\n" . $body . "\n");
        chmod($this->work . '/bin/ffmpeg', 0755);
        $old = (string)getenv('PATH');
        putenv('PATH=' . $this->work . '/bin:' . $old);
        try { $fn(); } finally { putenv('PATH=' . $old); }
    }

    private const FAKE_WRITE = 'for a in "$@"; do case "$a" in *.vtt) printf "WEBVTT\\n\\n00:00:01.000 --> 00:00:02.000\\nx\\n" > "$a";; esac; done';

    public function testNothingIsCachedWhenFfmpegFailsAfterWritingAValidLookingVtt(): void
    {
        // timeout (124) or a crash after the first cues: the file is truncated, a valid WEBVTT header proves nothing
        foreach ([124, 1] as $rc) {
            $this->withFakeFfmpeg(self::FAKE_WRITE . "\nexit $rc", function () use ($rc) {
                $db = $this->db();
                $r = subtitle_precache_run('/x.mkv', 5, [0, 1], $this->work . '/t.db', $this->work . '/lock', '/dev/null');
                $this->assertNotSame(0, $r, "rc $rc: the worker reports the failure");
                $this->assertSame(0, (int)$db->query('SELECT count(*) FROM subtitle_cache')->fetchColumn(), "rc $rc: nothing cached");
                $db = null; @unlink($this->work . '/t.db');
            });
        }
    }

    public function testAnUndecodableTrackDoesNotCostTheGoodOnes(): void
    {
        // group pass (two -map) fails; one by one: track 0 fine, track 1 refused
        $this->withFakeFfmpeg('n=0; for a in "$@"; do [ "$a" = "-map" ] && n=$((n+1)); done
if [ "$n" -gt 1 ]; then ' . self::FAKE_WRITE . '; exit 1; fi
case "$*" in *0:s:1*) exit 1;; esac
' . self::FAKE_WRITE . '; exit 0', function () {
            $db = $this->db();
            $r = subtitle_precache_run('/x.mkv', 5, [0, 1], $this->work . '/t.db', $this->work . '/lock', '/dev/null');
            $this->assertNotSame(0, $r);
            $this->assertSame([0], array_map('intval', $db->query('SELECT track FROM subtitle_cache')->fetchAll(PDO::FETCH_COLUMN)));
        });
    }

    public function testATimeoutIsNotRetriedTrackByTrack(): void
    {
        $this->withFakeFfmpeg('echo x >> ' . escapeshellarg($this->work . '/calls') . "\nexit 124", function () {
            $this->db();
            subtitle_precache_run('/x.mkv', 5, [0, 1, 2], $this->work . '/t.db', $this->work . '/lock', '/dev/null');
            $this->assertCount(1, file($this->work . '/calls'), 'one pass, no per-track retry after a timeout');
        });
    }

    public function testCommandIsBestEffortIoNotIdle(): void
    {
        $cmd = subtitle_precache_cmd('/f.mkv', [0], '/t', '/l');
        $this->assertStringContainsString('ionice -c 2 -n 7', $cmd);
        $this->assertStringNotContainsString('ionice -c 3', $cmd);
    }

    public function testOnlyKnownTextCodecsArePrecached(): void
    {
        foreach (['subrip', 'ass', 'ssa', 'webvtt', 'mov_text', 'text'] as $c) $this->assertTrue(subtitle_text_codec($c), $c);
        foreach ([null, '', 'unknown', 'hdmv_pgs_subtitle', 'dvd_subtitle'] as $c) $this->assertFalse(subtitle_text_codec($c), (string)$c);
        $subs = [['index' => 0, 'type' => 'text', 'codec' => 'subrip'], ['index' => 1, 'type' => 'text', 'codec' => 'unknown'], ['index' => 2, 'type' => 'text', 'codec' => null],
                 ['index' => 3, 'type' => 'image', 'codec' => 'hdmv_pgs_subtitle'], ['index' => 4, 'type' => 'text', 'codec' => 'ass']];
        $this->assertSame([0, 4], subtitle_precache_text_tracks($subs));
    }

    public function testASpawnedLockCountsAsRunningBeforeTheWorkerHoldsIt(): void
    {
        $lock = $this->work . '/pending.lock';
        $this->assertFalse(subtitle_precache_running($lock));
        touch($lock);                                   // what the spawn does, the worker has not started yet
        $this->assertTrue(subtitle_precache_running($lock));
        touch($lock, time() - 10);
        $this->assertFalse(subtitle_precache_running($lock), 'an old unheld lock file is not a running pre-cache');
    }

    public function testWorkerLeavesAnOldLockFileBehind(): void
    {
        $f = $this->fixture();
        if ($f === null) $this->markTestSkipped('ffmpeg/libx264 needed');
        $this->db();
        subtitle_precache_run($f, filemtime($f), [0], $this->work . '/t.db', $this->work . '/lock', '/dev/null');
        $this->assertFalse(subtitle_precache_running($this->work . '/lock'), 'finished: not "pending" for the next 2 s');
    }

    public function testAtMostTwoPrecachesRunAtOnce(): void
    {
        $held = [];
        for ($i = 1; $i <= SUBTITLE_PRECACHE_MAX; $i++) { $fp = fopen(subtitle_precache_slot_path($i), 'c'); $this->assertTrue(flock($fp, LOCK_EX | LOCK_NB)); $held[] = $fp; }
        $this->assertSame(2, SUBTITLE_PRECACHE_MAX);
        $this->db();
        $this->assertSame(5, subtitle_precache_run('/x.mkv', 5, [0], $this->work . '/t.db', $this->work . '/lock', '/dev/null'), 'no slot: skipped, nothing read');
        foreach ($held as $fp) { flock($fp, LOCK_UN); fclose($fp); }
    }

    public function testSpawnCommandUsesTheCliBinaryNotJustPhp(): void
    {
        $cmd = subtitle_precache_spawn_cmd('/f.mkv', 7, [1, 2], '/db', '/lock', '/log');
        $this->assertStringContainsString(escapeshellarg(find_php_cli()), $cmd);
        $this->assertStringStartsWith('setsid ', $cmd);
        $this->assertStringEndsWith('>/dev/null 2>&1 &', $cmd);
    }

    public function testSpawnTouchesTheLockSoARequestRightAfterSeesAPrecacheInProgress(): void
    {
        // The worker is replaced by /bin/true (PHP_CLI_BINARY): it never takes the flock. Only the touch of the spawn can make the
        // file look "running" to the subtitle request that follows the probe by a few ms.
        $db = $this->db();
        $script = $this->work . '/spawn.php';
        file_put_contents($script, '<?php define("DB_PATH", ' . var_export($this->work . '/t.db', true) . '); define("STREAM_SLOT_DIR", ' . var_export($this->work, true)
            . '); define("PHP_CLI_BINARY", "/bin/true"); require ' . var_export(__DIR__ . '/../functions.php', true)
            . '; $db = new PDO("sqlite:" . DB_PATH); subtitle_precache_spawn($db, "/x.mkv", 5, [["index" => 0, "type" => "text", "codec" => "subrip"]]);'
            . ' echo subtitle_precache_running(subtitle_precache_lock_path("/x.mkv")) ? "RUNNING" : "IDLE";');
        $this->assertSame('RUNNING', trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($script) . ' 2>&1')));
    }

    // ── T-review 2: huge files, per-track retry only after a quick failure, stale probe classification ──

    public function testPrecacheTimeoutGrowsWithTheFileSizeWithinBounds(): void
    {
        $this->assertSame(120, subtitle_precache_timeout(0));
        $this->assertSame(120, subtitle_precache_timeout(2 * 1024 ** 3));
        $this->assertSame(60 + 10 * 1024 / 40, subtitle_precache_timeout(10 * 1024 ** 3), '60 s + size at 40 MB/s');
        $this->assertSame(60 + (int)(79 * 1024 / 40), subtitle_precache_timeout(79 * 1024 ** 3));
        $this->assertSame(2400, subtitle_precache_timeout(500 * 1024 ** 3));
    }

    public function testCommandUsesThePrecacheTimeoutOfTheFileNotTheOnDemandOne(): void
    {
        $this->assertStringStartsWith('timeout 777 ', subtitle_precache_cmd('/f.mkv', [0], '/t', '/l', 777));
        $f = $this->work . '/big.mkv';
        $fp = fopen($f, 'w'); ftruncate($fp, 40 * 1024 ** 3); fclose($fp);   // sparse
        $this->assertStringStartsWith('timeout ' . subtitle_precache_timeout(40 * 1024 ** 3) . ' ', subtitle_precache_cmd($f, [0], '/t', '/l'));
    }

    public function testOnDemandExtractionIsRefusedAboveWhatTheTimeoutCanRead(): void
    {
        $this->assertSame(SUBTITLE_EXTRACT_TIMEOUT * 80 * 1024 * 1024, SUBTITLE_ONDEMAND_MAX_BYTES);
        $this->assertTrue(subtitle_ondemand_allowed(SUBTITLE_ONDEMAND_MAX_BYTES));
        $this->assertFalse(subtitle_ondemand_allowed(SUBTITLE_ONDEMAND_MAX_BYTES + 1));
    }

    public function testGroupFailingAfterALongReadIsNotRetriedTrackByTrack(): void
    {
        $this->withFakeFfmpeg('echo x >> ' . escapeshellarg($this->work . '/calls') . "
sleep 1
exit 1", function () {
            $this->db();
            $r = subtitle_precache_run('/x.mkv', 5, [0, 1, 2], $this->work . '/t.db', $this->work . '/lock', '/dev/null', 0);
            $this->assertSame(4, $r);
            $this->assertCount(1, file($this->work . '/calls'), 'the group ran long before failing: a retry per track would read the huge file again 3 times');
        });
    }

    public function testGroupFailingQuicklyIsRetriedTrackByTrack(): void
    {
        $this->withFakeFfmpeg('echo x >> ' . escapeshellarg($this->work . '/calls') . "
exit 1", function () {
            $this->db();
            subtitle_precache_run('/x.mkv', 5, [0, 1, 2], $this->work . '/t.db', $this->work . '/lock', '/dev/null');
            $this->assertCount(4, file($this->work . '/calls'), 'group + one per track');
        });
    }

    public function testATrackThatTimesOutStopsTheTrackByTrackRetry(): void
    {
        $this->withFakeFfmpeg('echo x >> ' . escapeshellarg($this->work . '/calls') . '
n=0; for a in "$@"; do [ "$a" = "-map" ] && n=$((n+1)); done
if [ "$n" -gt 1 ]; then exit 1; fi
exit 124', function () {
            $this->db();
            $r = subtitle_precache_run('/x.mkv', 5, [0, 1, 2], $this->work . '/t.db', $this->work . '/lock', '/dev/null');
            $this->assertSame(4, $r);
            $this->assertCount(2, file($this->work . '/calls'), 'the group, then the first track only: the other two would time out as well');
        });
    }

    public function testAFailedPassLeavesAMarkerAndASuccessRemovesIt(): void
    {
        $f = $this->fixture();
        if ($f === null) $this->markTestSkipped('ffmpeg/libx264 needed');
        $this->db();
        $lock = $this->work . '/lock';
        $this->withFakeFfmpeg('exit 124', function () use ($lock) {
            subtitle_precache_run('/x.mkv', 5, [0], $this->work . '/t.db', $lock, '/dev/null');
        });
        $this->assertTrue(subtitle_precache_failed($lock), 'recent failure remembered');
        subtitle_precache_run($f, filemtime($f), [0], $this->work . '/t.db', $lock, '/dev/null');
        $this->assertFalse(subtitle_precache_failed($lock));
    }

    public function testStaleProbeSubtitlesAreReclassified(): void
    {
        $subs = [
            ['index' => 0, 'type' => 'text', 'codec' => null, 'label' => 'FRE — WebVTT'],
            ['index' => 1, 'type' => 'text', 'codec' => 'subrip', 'label' => 'FR'],
            ['index' => 2, 'type' => 'image', 'codec' => 'hdmv_pgs_subtitle', 'label' => 'FR ★'],
            ['index' => 3, 'type' => 'unknown', 'codec' => null, 'label' => 'EN (non pris en charge)'],
        ];
        $out = subtitle_probe_reclassify($subs);
        $this->assertSame(['unknown', 'text', 'image', 'unknown'], array_column($out, 'type'));
        $this->assertSame('FRE — WebVTT (non pris en charge)', $out[0]['label']);
        $this->assertSame('FR', $out[1]['label']);
        $this->assertSame('FR ★', $out[2]['label']);
        $this->assertSame('EN (non pris en charge)', $out[3]['label'], 'not labelled twice');
    }

    public function testServerWaitIsShortThePlayerDoesTheLongWaiting(): void
    {
        $this->assertLessThanOrEqual(5, SUBTITLE_PRECACHE_WAIT);
    }

    // ── Click on Télécharger ──

    /** Starts the real detached worker on a fake ffmpeg that hangs; returns its lock path once ffmpeg runs. */
    private function hangingWorker(): string
    {
        $lock = $this->work . '/lock';
        touch($lock);
        shell_exec(subtitle_precache_spawn_cmd('/x.mkv', 5, [0, 1], $this->work . '/t.db', $lock, '/dev/null'));
        for ($i = 0; $i < 100 && !is_file($this->work . '/calls'); $i++) usleep(50000);
        $this->assertFileExists($this->work . '/calls', 'the worker started ffmpeg');
        return $lock;
    }

    private function hangingFfmpeg(): string
    {
        // like ffmpeg, answers TERM with rc 255, which is none of the "killed" codes
        return 'trap "echo term >> ' . $this->work . '/term; exit 255" TERM; echo $$ >> ' . $this->work . '/calls; i=0; while [ $i -lt 200 ]; do sleep 0.1; i=$((i+1)); done';
    }

    public function testCancelStopsTheRunningPassWithoutMarkingItFailedNorRetryingIt(): void
    {
        $this->withFakeFfmpeg($this->hangingFfmpeg(), function () {
            $this->db();
            $lock = $this->hangingWorker();
            touch($lock, time() - 10); // not "just spawned": only the held lock says it runs
            $this->assertTrue(subtitle_precache_cancel($lock));
            for ($i = 0; $i < 60 && subtitle_precache_running($lock); $i++) usleep(50000);
            $this->assertFalse(subtitle_precache_running($lock), 'the worker is gone');
            $this->assertFileExists($this->work . '/term', 'ffmpeg itself got the signal');
            $this->assertCount(1, file($this->work . '/calls'), 'no track by track retry');
            $this->assertFalse(subtitle_precache_failed($lock), 'a cancel is not a failure');
            $this->assertSame([], glob(sys_get_temp_dir() . '/sb_subpre_job_*') ?: [], 'the worker cleaned its temp dir');
        });
    }

    public function testCancelBeforeTheWorkerHoldsItsLockStopsItAtItsStart(): void
    {
        $this->withFakeFfmpeg('echo x >> ' . $this->work . '/calls', function () {
            $this->db();
            $lock = $this->work . '/lock';
            $this->assertFalse(subtitle_precache_cancel($lock), 'nothing runs yet');
            $this->assertSame(6, subtitle_precache_run('/x.mkv', 5, [0], $this->work . '/t.db', $lock, '/dev/null'));
            $this->assertFileDoesNotExist($this->work . '/calls');
            touch($lock . '.cancel', time() - 10);
            $this->assertNotSame(6, subtitle_precache_run('/x.mkv', 5, [0], $this->work . '/t.db', $lock, '/dev/null'), 'an old cancel no longer counts');
        });
    }

    public function testCancelNeverSignalsARecycledPid(): void
    {
        $this->withFakeFfmpeg($this->hangingFfmpeg(), function () {
            $this->db();
            $lock = $this->hangingWorker();
            $real = (string)file_get_contents($lock);
            file_put_contents($lock, explode('|', $real)[0] . '|1');
            $this->assertFalse(subtitle_precache_cancel($lock));
            usleep(300000);
            $this->assertFileDoesNotExist($this->work . '/term');
            file_put_contents($lock, $real);
            $this->assertTrue(subtitle_precache_cancel($lock));
            for ($i = 0; $i < 60 && subtitle_precache_running($lock); $i++) usleep(50000);
        });
    }

    public function testAProbeAnsweringAfterTheClickStartsNoPreCache(): void
    {
        $code = 'define("STREAM_SLOT_DIR", $argv[1]); define("DB_PATH", $argv[1] . "/t.db"); require $argv[2];'
            . ' $db = new PDO("sqlite:" . DB_PATH); $lock = subtitle_precache_lock_path("/x.mkv"); subtitle_precache_cancel($lock);'
            . ' if ($argv[3] === "old") touch($lock . ".cancel", time() - 120);'
            . ' subtitle_precache_spawn($db, "/x.mkv", 5, [["index" => 0, "type" => "text", "codec" => "subrip"]]);'
            . ' echo is_file($lock) ? "SPAWNED" : "NONE";';
        $this->db();
        foreach (['fresh' => 'NONE', 'old' => 'SPAWNED'] as $when => $want) {
            $this->withFakeFfmpeg('exit 0', function () use ($code, $when, $want) {
                $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' ' . escapeshellarg($this->work) . ' ' . escapeshellarg(dirname(__DIR__) . '/functions.php') . ' ' . $when . ' 2>/dev/null');
                $this->assertStringEndsWith($want, (string)$out, $when);
            });
        }
    }
}
