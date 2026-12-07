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
        flock($fp, LOCK_UN); fclose($fp);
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
}
