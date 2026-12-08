<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AppHttpHarness.php';

/**
 * Real download.php behind php -S, real files, real ffmpeg: what a holder of a share link can make the
 * server read or run. ffmpeg and ffprobe go through logging wrappers so that "nothing was spawned" is checkable.
 */
class ShareFileAccessHttpTest extends TestCase
{
    private static ?AppHttpHarness $app = null;
    private static string $bin = '';
    private static string $oldPath = '';
    /** @var list<resource> */
    private array $heldStreams = [];

    public static function setUpBeforeClass(): void
    {
        $realFfmpeg = trim((string)shell_exec('command -v ffmpeg'));
        $realFfprobe = trim((string)shell_exec('command -v ffprobe'));
        if ($realFfmpeg === '' || $realFfprobe === '') self::markTestSkipped('ffmpeg is needed');
        self::$bin = sys_get_temp_dir() . '/sb_wrap_' . bin2hex(random_bytes(6));
        mkdir(self::$bin, 0755, true);
        foreach (['ffmpeg' => $realFfmpeg, 'ffprobe' => $realFfprobe] as $name => $real) {
            // While the "hang" file exists the tool logs, then stays alive for as many seconds as it says, without output.
            $hang = escapeshellarg(self::$bin . '/hang');
            $realSleep = escapeshellarg(trim((string)shell_exec('command -v sleep')));
            file_put_contents(self::$bin . "/$name", "#!/bin/sh\necho \"\$*\" >> " . escapeshellarg(self::$bin . "/$name.calls")
                . "\n[ -e $hang ] && exec $realSleep \"\$(cat $hang)\"\nexec " . escapeshellarg($real) . " \"\$@\"\n");
            chmod(self::$bin . "/$name", 0755);
        }
        // The HLS watchdog naps 30 s between two looks at its ffmpeg: shortened, so that a replay does not wait for it.
        file_put_contents(self::$bin . '/sleep', "#!/bin/sh\n[ \"\$1\" = 30 ] && set -- 0.3\nexec " . escapeshellarg(trim((string)shell_exec('command -v sleep'))) . " \"\$@\"\n");
        chmod(self::$bin . '/sleep', 0755);
        self::$oldPath = (string)getenv('PATH');
        putenv('PATH=' . self::$bin . ':' . self::$oldPath);
        putenv('PHP_CLI_SERVER_WORKERS=4'); // a held stream must not block the next request
        self::$app = AppHttpHarness::start();
        putenv('PATH=' . self::$oldPath);
        putenv('PHP_CLI_SERVER_WORKERS');
        if (self::$app === null) self::markTestSkipped('php -S did not start');
    }

    public static function tearDownAfterClass(): void
    {
        self::$app?->stop();
        if (self::$bin !== '') ComicFixtures::rmrf(self::$bin);
    }

    protected function setUp(): void
    {
        $db = self::$app->db();
        $db->exec('DELETE FROM links');
        $db->exec('DELETE FROM probe_cache');
        $media = self::$app->work . '/media';
        ComicFixtures::rmrf($media);
        ComicFixtures::rmrf(self::$app->work . '/hls_cache');
        mkdir("$media/share", 0755, true);
        @unlink(self::$bin . '/ffmpeg.calls');
        @unlink(self::$bin . '/ffprobe.calls');
        @unlink(self::$bin . '/hang');
        array_map('unlink', glob(self::$app->work . '/sharebox_subprecache_*') ?: []);
        $w = self::$app->work;
        self::$app->setConfig($this->baseConfig());
    }

    protected function tearDown(): void
    {
        foreach ($this->heldStreams as $held) {
            proc_terminate($held);
            proc_close($held);
        }
        $this->heldStreams = [];
        if (is_file(self::$bin . '/hang')) {
            $hung = 'sleep' . "\0" . trim((string)file_get_contents(self::$bin . '/hang')) . "\0";
            foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $cmdline) {
                if (str_ends_with((string)@file_get_contents($cmdline), $hung)) posix_kill((int)substr($cmdline, 6), SIGKILL);
            }
        }
    }

    /** Opens a stream as a viewer that keeps reading while the tool hangs. Returns once the tool is running. */
    private function holdStream(string $url, string $cookieJar, string $seconds): void
    {
        file_put_contents(self::$bin . '/hang', $seconds);
        $before = substr_count($this->spawned('ffmpeg'), "\n");
        $cmd = 'exec curl -s -m 10 -o /dev/null -c ' . escapeshellarg($cookieJar) . ' ' . escapeshellarg(self::$app->url($url));
        $this->heldStreams[] = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
        for ($i = 0; $i < 100 && substr_count($this->spawned('ffmpeg'), "\n") <= $before; $i++) usleep(50000);
        $this->assertGreaterThan($before, substr_count($this->spawned('ffmpeg'), "\n"), 'the held stream never started');
    }

    private function baseConfig(): string
    {
        $w = self::$app->work;
        return "define('STREAM_SLOT_DIR', '$w'); define('PROBE_SLOT_DIR', '$w'); define('UHD_LOCK_PATH', '$w/uhd.lock'); define('FFMPEG_HW_ACCEL', 'none');\n";
    }

    private function share(string $token, string $path, string $type = 'dir', ?int $maxDownloads = null): void
    {
        self::$app->db()->prepare('INSERT INTO links (token, path, type, name, max_downloads) VALUES (?, ?, ?, ?, ?)')
            ->execute([$token, $path, $type, basename($path), $maxDownloads]);
    }

    private function spawned(string $tool): string
    {
        return is_file(self::$bin . "/$tool.calls") ? (string)file_get_contents(self::$bin . "/$tool.calls") : '';
    }

    /** @return array<string,array{0:string}> */
    public static function mediaEndpoints(): array
    {
        return [
            'probe' => ['probe=1'],
            'subtitle' => ['subtitle=0'],
            'keyframe' => ['keyframe=1'],
            'keyframe_thumb' => ['keyframe_thumb=1'],
        ];
    }

    public function testRealMediaIsProbedThroughTheWrapper(): void
    {
        $video = self::$app->work . '/media/share/film.mp4';
        $this->makeVideo($video);
        $this->share('real-tok', $video, 'file');

        $r = self::$app->request('GET', '/dl/real-tok?probe=1');

        $this->assertSame(200, $r['code']);
        $this->assertStringContainsString('film.mp4', $this->spawned('ffprobe'), 'the wrapper must see a real probe, or the planted-playlist test proves nothing');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mediaEndpoints')]
    public function testPlantedPlaylistIsNeverHandedToFfmpeg(string $query): void
    {
        $media = self::$app->work . '/media';
        file_put_contents("$media/secret.txt", "TOP SECRET");
        file_put_contents("$media/share/x.m3u8", "#EXTM3U\n#EXTINF:1,\n$media/secret.txt\n");
        $this->share('plant-tok', "$media/share");

        $r = self::$app->request('GET', '/dl/plant-tok?p=x.m3u8&' . $query);

        $this->assertSame(404, $r['code'], $r['body']);
        $this->assertSame('', $this->spawned('ffprobe'));
        $this->assertSame('', $this->spawned('ffmpeg'));
    }

    private function plantDashManifestPointingOutside(): string
    {
        $w = self::$app->work;
        is_dir("$w/mpd-outside") || mkdir("$w/mpd-outside");
        exec('ffmpeg -v error -f lavfi -i testsrc=duration=1:size=160x90:rate=10 -c:v libx264 -pix_fmt yuv420p -y ' . escapeshellarg("$w/mpd-outside/film.mp4") . ' 2>&1', $out, $rc);
        $this->assertSame(0, $rc, implode("\n", $out));
        file_put_contents("$w/media/share/evil.mp4", '<?xml version="1.0"?>'
            . '<MPD xmlns="urn:mpeg:dash:schema:mpd:2011" type="static" mediaPresentationDuration="PT1S" minBufferTime="PT1S" profiles="urn:mpeg:dash:profile:isoff-on-demand:2011">'
            . '<Period><AdaptationSet mimeType="video/mp4"><Representation id="1" bandwidth="1000">'
            . "<BaseURL>file://$w/mpd-outside/film.mp4</BaseURL>"
            . '<SegmentBase indexRange="0-0"/></Representation></AdaptationSet></Period></MPD>');
        $this->share('mpd-tok', "$w/media/share");
        return 'mpd-tok';
    }

    public function testManifestNamedMp4CannotMakeProbeReadAFileOutsideTheShare(): void
    {
        $token = $this->plantDashManifestPointingOutside();

        $r = self::$app->request('GET', "/dl/$token?p=evil.mp4&probe=1");

        $this->assertStringNotContainsString('h264', $r['body'], 'the probe returned the streams of the outside file');
        $this->assertStringNotContainsString('"audio":[{', $r['body']);
    }

    public function testManifestNamedMp4CannotMakeKeyframeThumbReturnAFrameOfAFileOutsideTheShare(): void
    {
        $token = $this->plantDashManifestPointingOutside();

        $r = self::$app->request('GET', "/dl/$token?p=evil.mp4&keyframe_thumb=0");

        $this->assertFalse(str_starts_with($r['body'], "\xFF\xD8"), 'a JPEG frame of the outside file came back');
    }

    /** @return array<string,array{string, list<string>}> extension => [ffmpeg output args] */
    public static function supportedMedia(): array
    {
        $v = ['-f', 'lavfi', '-i', 'testsrc=duration=1:size=160x90:rate=10'];
        $a = ['-f', 'lavfi', '-i', 'sine=duration=1'];
        return [
            'mp4' => ['mp4', array_merge($v, ['-c:v', 'libx264', '-pix_fmt', 'yuv420p'])],
            'm4v' => ['m4v', array_merge($v, ['-c:v', 'libx264', '-pix_fmt', 'yuv420p'])],
            'mov' => ['mov', array_merge($v, ['-c:v', 'libx264', '-pix_fmt', 'yuv420p'])],
            'mkv' => ['mkv', array_merge($v, ['-c:v', 'libx264', '-pix_fmt', 'yuv420p'])],
            'webm' => ['webm', array_merge($v, ['-c:v', 'libvpx'])],
            'avi' => ['avi', array_merge($v, ['-c:v', 'mpeg4'])],
            'mp3' => ['mp3', array_merge($a, ['-c:a', 'libmp3lame'])],
            'aac' => ['aac', array_merge($a, ['-c:a', 'aac'])],
            'm4a' => ['m4a', array_merge($a, ['-c:a', 'aac'])],
            'm4b' => ['m4b', array_merge($a, ['-c:a', 'aac', '-f', 'ipod'])],
            'flac' => ['flac', array_merge($a, ['-c:a', 'flac'])],
            'ogg' => ['ogg', array_merge($a, ['-c:a', 'libvorbis'])],
            'oga' => ['oga', array_merge($a, ['-c:a', 'libvorbis'])],
            'opus' => ['opus', array_merge($a, ['-c:a', 'libopus'])],
            'wav' => ['wav', $a],
            'mpegts in a .mp4 name' => ['mp4', array_merge($v, ['-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-f', 'mpegts'])],
        ];
    }

    /** @param list<string> $encodeArgs */
    #[\PHPUnit\Framework\Attributes\DataProvider('supportedMedia')]
    public function testEverySupportedMediaTypeStillProbes(string $ext, array $encodeArgs): void
    {
        $file = self::$app->work . "/media/share/clip.$ext";
        exec('ffmpeg -v error ' . implode(' ', array_map('escapeshellarg', $encodeArgs)) . ' -y ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        if ($rc !== 0) $this->markTestSkipped("this ffmpeg cannot make a .$ext: " . implode(' ', $out));
        $this->share('ext-tok', $file, 'file');

        $r = self::$app->request('GET', '/dl/ext-tok?probe=1');
        $probed = json_decode($r['body'], true);

        $this->assertSame(200, $r['code'], $r['body']);
        $this->assertIsArray($probed, $r['body']);
        $this->assertGreaterThan(0, $probed['duration'] ?? 0, "a .$ext file must still be read: " . $r['body']);
    }

    private function makeVideo(string $path): void
    {
        exec('ffmpeg -v error -f lavfi -i testsrc=duration=1:size=160x90:rate=10 -f lavfi -i sine=duration=1 -shortest'
            . ' -c:v libx264 -pix_fmt yuv420p -c:a aac -y ' . escapeshellarg($path) . ' 2>&1', $out, $rc);
        $this->assertSame(0, $rc, implode("\n", $out));
        @unlink(self::$bin . '/ffmpeg.calls');
    }

    private function downloadCount(string $token): int
    {
        return (int)self::$app->db()->query("SELECT download_count FROM links WHERE token = " . self::$app->db()->quote($token))->fetchColumn();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('streamModes')]
    public function testLimitedLinkCountsOneStreamPerSession(string $mode): void
    {
        $video = self::$app->work . '/media/share/film.mp4';
        $this->makeVideo($video);
        $this->share('limited-tok', $video, 'file', 1);
        $url = "/dl/limited-tok?stream=$mode";

        $first = self::$app->request('GET', $url);
        $cookie = AppHttpHarness::cookieFrom($first);
        $this->assertSame(200, $first['code']);
        $this->assertNotNull($cookie, 'a counted viewer needs a session to be recognised later');
        $again = self::$app->request('GET', $url, ['Cookie' => $cookie]);
        $this->assertSame(200, $again['code'], 'the same session streams the link again for free');
        $this->assertSame(1, $this->downloadCount('limited-tok'));

        $other = self::$app->request('GET', $url);
        $this->assertSame(410, $other['code'], 'a new viewer finds the link spent');
        $plain = self::$app->request('GET', '/dl/limited-tok');
        $this->assertSame(410, $plain['code'], 'and so does a plain download');
    }

    /** @return array<string,array{0:string}> */
    public static function streamModes(): array
    {
        return ['native' => ['1'], 'transcode' => ['transcode']];
    }

    public function testHeadAndSlotCheckAreNotCounted(): void
    {
        $video = self::$app->work . '/media/share/film.mp4';
        $this->makeVideo($video);
        $this->share('probe-tok', $video, 'file', 1);

        $head = self::$app->request('HEAD', '/dl/probe-tok?stream=1');
        $this->assertSame(200, $head['code']);
        $slot = self::$app->request('GET', '/dl/probe-tok?stream=transcode&slotcheck=1');
        $this->assertSame(0, $this->downloadCount('probe-tok'));
        $this->assertSame(200, self::$app->request('GET', '/dl/probe-tok?stream=1')['code'], 'the real viewer still gets in');
    }

    public function testPlainDownloadStillCountsOnceAndBlocksStreams(): void
    {
        $video = self::$app->work . '/media/share/film.mp4';
        $this->makeVideo($video);
        $this->share('plain-tok', $video, 'file', 1);

        $this->assertSame(200, self::$app->request('GET', '/dl/plain-tok')['code']);
        $this->assertSame(410, self::$app->request('GET', '/dl/plain-tok?stream=1')['code']);
    }

    public function testTwoAnonymousViewersOnTheSameAddressAreTwoViewers(): void
    {
        $video = self::$app->work . '/media/share/uhd.mp4';
        $this->makeVideo($video);
        $this->share('uhd-tok', $video, 'file');
        self::$app->db()->prepare('INSERT INTO probe_cache (path, mtime, result) VALUES (?, ?, ?)')
            ->execute([realpath($video), filemtime($video), json_encode(['videoHeight' => 2160, 'audio' => [['index' => 0]]])]);

        // A same-holder request waits this long for the slot: longer than the held stream, so that a takeover would succeed.
        self::$app->setConfig($this->baseConfig() . "define('UHD_TAKEOVER_WAIT', 8);\n");
        $this->holdStream('/dl/uhd-tok?stream=transcode', self::$app->work . '/jar-a', '5');
        $second = self::$app->request('GET', '/dl/uhd-tok?stream=transcode');

        $this->assertSame(503, $second['code'], 'the second viewer must be refused, not take the slot over');
    }

    private function lockedStreamSlots(): int
    {
        $locked = 0;
        for ($i = 1; $i <= 3; $i++) {
            $fp = fopen(self::$app->work . "/sharebox_stream_slot_$i.lock", 'c');
            if (flock($fp, LOCK_EX | LOCK_NB)) flock($fp, LOCK_UN); else $locked++;
            fclose($fp);
        }
        return $locked;
    }

    public function testFailedHlsStartsFreeTheirStreamSlotsAtOnce(): void
    {
        $video = self::$app->work . '/media/share/film.mp4';
        $this->makeVideo($video);
        $this->share('hls-tok', $video, 'file');

        // A missing audio track makes ffmpeg die at once. Each start used to keep its slot for the cache cleanup (~2 min).
        foreach ([7, 8, 9] as $badTrack) {
            $r = self::$app->request('GET', "/dl/hls-tok?stream=hls&audio=$badTrack");
            $this->assertSame(504, $r['code']);
        }

        $this->assertSame(0, $this->lockedStreamSlots());
        $victim = self::$app->request('GET', '/dl/hls-tok?stream=transcode');
        $this->assertNotSame(503, $victim['code']);
    }

    public function testDetachedHlsFfmpegStillHoldsItsSlotWhileAlive(): void
    {
        $video = self::$app->work . '/media/share/film.mp4';
        $this->makeVideo($video);
        $this->share('hls-live-tok', $video, 'file');

        $this->holdStream('/dl/hls-live-tok?stream=hls', self::$app->work . '/jar-hls', '4');

        $this->assertSame(1, $this->lockedStreamSlots());
    }

    public function testRefusedHlsRequestLeavesNoCacheDirectory(): void
    {
        $video = self::$app->work . '/media/share/uhd.mp4';
        $this->makeVideo($video);
        $this->share('uhd-hls-tok', $video, 'file');
        self::$app->db()->prepare('INSERT INTO probe_cache (path, mtime, result) VALUES (?, ?, ?)')
            ->execute([realpath($video), filemtime($video), json_encode(['videoHeight' => 2160, 'audio' => [['index' => 0]]])]);

        $this->holdStream('/dl/uhd-hls-tok?stream=transcode', self::$app->work . '/jar-a', '5');
        $refused = self::$app->request('GET', '/dl/uhd-hls-tok?stream=hls');

        $this->assertSame(503, $refused['code']);
        $this->assertSame([], glob(self::$app->work . '/hls_cache/hls_*') ?: []);
    }

    /** A real mkv with two text subtitle tracks. */
    private function makeSubtitledVideo(string $path): void
    {
        $srt = self::$app->work . '/s.srt';
        file_put_contents($srt, "1\n00:00:00,000 --> 00:00:00,900\nHello\n");
        exec('ffmpeg -v error -f lavfi -i testsrc=duration=1:size=160x90:rate=10 -i ' . escapeshellarg($srt) . ' -i ' . escapeshellarg($srt)
            . ' -map 0 -map 1 -map 2 -c:v libx264 -pix_fmt yuv420p -c:s srt -y ' . escapeshellarg($path) . ' 2>&1', $out, $rc);
        $this->assertSame(0, $rc, implode("\n", $out));
        @unlink(self::$bin . '/ffmpeg.calls');
    }

    /** A file too big for the on-demand extraction: only the pre-cache reads it. Sparse, never really read here. */
    private function makeHugeFile(string $path, array $textTracks): void
    {
        $fp = fopen($path, 'w');
        ftruncate($fp, SUBTITLE_ONDEMAND_MAX_BYTES + 1);
        fclose($fp);
        $subs = array_map(fn($i) => ['index' => $i, 'type' => 'text', 'codec' => 'subrip'], $textTracks);
        self::$app->db()->prepare('INSERT INTO probe_cache (path, mtime, result) VALUES (?, ?, ?)')
            ->execute([realpath($path), filemtime($path), json_encode(['subtitles' => $subs])]);
    }

    /** @return list<resource> */
    private function holdPrecacheSlots(): array
    {
        $held = [];
        for ($i = 1; $i <= 2; $i++) {
            $fp = fopen(self::$app->work . "/sharebox_subprecache_slot_$i.lock", 'c');
            $this->assertTrue(flock($fp, LOCK_EX | LOCK_NB));
            $held[] = $fp;
        }
        return $held;
    }

    private function precacheWorkerLock(string $video): string
    {
        return self::$app->work . '/sharebox_subprecache_' . md5(realpath($video)) . '.lock';
    }

    public function testSubtitleOfATrackTheProbeDoesNotKnowSpawnsNothing(): void
    {
        $video = self::$app->work . '/media/share/huge.mkv';
        $this->makeHugeFile($video, [0, 1]);
        $this->share('huge-tok', $video, 'file');

        $r = self::$app->request('GET', '/dl/huge-tok?subtitle=99');

        $this->assertSame(404, $r['code']);
        $this->assertFileDoesNotExist($this->precacheWorkerLock($video), 'no worker may be launched for a track that does not exist');
        $this->assertSame('', $this->spawned('ffmpeg'));
    }

    public function testHugeFileSubtitleWithBothPrecacheSlotsTakenAnswersBusyAndSpawnsNothing(): void
    {
        $video = self::$app->work . '/media/share/huge.mkv';
        $this->makeHugeFile($video, [0, 1]);
        $this->share('huge-tok', $video, 'file');
        $held = $this->holdPrecacheSlots();

        $r = self::$app->request('GET', '/dl/huge-tok?subtitle=0');

        $this->assertSame(503, $r['code']);
        $this->assertSame('15', AppHttpHarness::header($r, 'Retry-After'));
        $this->assertFileDoesNotExist($this->precacheWorkerLock($video));
        foreach ($held as $fp) fclose($fp);
    }

    public function testProbeRequestsSpawnNoPrecacheWorkerWhileBothSlotsAreTaken(): void
    {
        $video = self::$app->work . '/media/share/film.mkv';
        $this->makeSubtitledVideo($video);
        $this->share('film-tok', $video, 'file');
        $held = $this->holdPrecacheSlots();

        foreach (range(1, 5) as $unused) {
            $this->assertSame(200, self::$app->request('GET', '/dl/film-tok?probe=1')['code']);
        }

        $this->assertFileDoesNotExist($this->precacheWorkerLock($video));
        foreach ($held as $fp) fclose($fp);
    }

    public function testOnDemandSubtitleExtractionNeedsAFreePrecacheSlot(): void
    {
        $video = self::$app->work . '/media/share/film.mkv';
        $this->makeSubtitledVideo($video);
        $this->share('film-tok', $video, 'file');
        $held = $this->holdPrecacheSlots();

        $busy = self::$app->request('GET', '/dl/film-tok?subtitle=0');
        foreach ($held as $fp) fclose($fp);
        $free = self::$app->request('GET', '/dl/film-tok?subtitle=1');

        $this->assertSame(503, $busy['code']);
        $this->assertSame('4', AppHttpHarness::header($busy, 'Retry-After'));
        $this->assertSame(200, $free['code']);
        $this->assertStringStartsWith('WEBVTT', $free['body']);
    }

    public function testKeyframeThumbAnswersNoThumbWhenItsSemaphoreIsFull(): void
    {
        $video = self::$app->work . '/media/share/film.mp4';
        $this->makeVideo($video);
        $this->share('film-tok', $video, 'file');

        $free = self::$app->request('GET', '/dl/film-tok?keyframe_thumb=0.2');
        $this->assertSame(200, $free['code']);
        $this->assertSame('image/jpeg', AppHttpHarness::header($free, 'Content-Type'));

        @unlink(self::$bin . '/ffmpeg.calls');
        $held = [];
        for ($i = 1; $i <= 2; $i++) {
            $fp = fopen(self::$app->work . "/sharebox_thumb_slot_$i.lock", 'c');
            $this->assertTrue(flock($fp, LOCK_EX | LOCK_NB));
            $held[] = $fp;
        }
        $busy = self::$app->request('GET', '/dl/film-tok?keyframe_thumb=0.2');
        foreach ($held as $fp) fclose($fp);

        $this->assertSame(204, $busy['code']);
        $this->assertSame('', $this->spawned('ffmpeg'));
    }

    /** @return list<string> entry names of a ZIP response, sorted */
    private function zipEntries(string $body): array
    {
        $file = self::$app->work . '/got.zip';
        file_put_contents($file, $body);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($file) === true, 'not a ZIP: ' . substr($body, 0, 200));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) $names[] = $zip->getNameIndex($i);
        $contents = [];
        foreach ($names as $name) $contents[$name] = (string)$zip->getFromName($name);
        $zip->close();
        unlink($file);
        ksort($contents);
        $this->zipContents = $contents;
        return array_keys($contents);
    }

    /** @var array<string,string> */
    private array $zipContents = [];

    public function testZipLeavesOutASymlinkToAFileOutsideTheShare(): void
    {
        $w = self::$app->work;
        file_put_contents("$w/secret.txt", 'TOP SECRET');
        mkdir("$w/outside-dir");
        file_put_contents("$w/outside-dir/hidden.txt", 'HIDDEN');
        $dir = "$w/media/share/album";
        mkdir($dir, 0755, true);
        file_put_contents("$dir/a.txt", 'A');
        symlink("$w/secret.txt", "$dir/leak.txt");
        symlink("$w/outside-dir", "$dir/leakdir");
        $this->share('zip-tok', "$w/media/share");

        $r = self::$app->request('GET', '/dl/zip-tok?p=album&zip=1');

        $this->assertSame(['album/a.txt'], $this->zipEntries($r['body']));
        $this->assertStringNotContainsString('TOP SECRET', implode('', $this->zipContents));
    }

    private function limitedFolder(): void
    {
        $w = self::$app->work;
        mkdir("$w/media/share/album", 0755, true);
        file_put_contents("$w/media/share/album/a.txt", 'A');
        $this->share('zip-tok', "$w/media/share", 'dir', 1);
    }

    public function testZipCountsAsOneDownloadOfAFolderLinkWithALimit(): void
    {
        $this->limitedFolder();

        $this->assertSame(200, self::$app->request('GET', '/dl/zip-tok?p=album')['code'], 'browsing is not counted');
        $this->assertSame(0, $this->downloadCount('zip-tok'));
        $first = self::$app->request('GET', '/dl/zip-tok?p=album&zip=1');
        $second = self::$app->request('GET', '/dl/zip-tok?p=album&zip=1');

        $this->assertSame(200, $first['code']);
        $this->assertSame(1, $this->downloadCount('zip-tok'));
        $this->assertSame(410, $second['code']);
        $this->assertSame(1, $this->downloadCount('zip-tok'));
    }

    public function testBrowsingAndFilesOfAFolderLinkKeepWorkingAfterItsZipLimit(): void
    {
        $this->limitedFolder();
        self::$app->request('GET', '/dl/zip-tok?p=album&zip=1');

        $this->assertSame(1, $this->downloadCount('zip-tok'));
        $this->assertSame(200, self::$app->request('GET', '/dl/zip-tok')['code'], 'root listing');
        $this->assertSame(200, self::$app->request('GET', '/dl/zip-tok?p=album')['code'], 'sub listing');
        $this->assertSame(200, self::$app->request('GET', '/dl/zip-tok?p=album/a.txt')['code'], 'a file inside');
        $this->assertSame(1, $this->downloadCount('zip-tok'));
    }

    public function testRefusedZipsDoNotUseADownload(): void
    {
        $w = self::$app->work;
        self::$app->setConfig($this->baseConfig() . "define('MAX_ZIP_FILES', 1);\n");
        mkdir("$w/media/share/big", 0755, true);
        mkdir("$w/media/share/empty", 0755, true);
        foreach (['a', 'b'] as $name) file_put_contents("$w/media/share/big/$name.txt", $name);
        $this->share('zip-tok', "$w/media/share", 'dir', 1);

        $tooBig = self::$app->request('GET', '/dl/zip-tok?p=big&zip=1');
        $empty = self::$app->request('GET', '/dl/zip-tok?p=empty&zip=1');

        $this->assertSame(413, $tooBig['code']);
        $this->assertSame(404, $empty['code']);
        $this->assertSame(0, $this->downloadCount('zip-tok'));
    }

    public function testHeadOnAZipIsNotADownload(): void
    {
        $this->limitedFolder();

        $head = self::$app->request('HEAD', '/dl/zip-tok?p=album&zip=1');

        $this->assertSame(0, $this->downloadCount('zip-tok'));
        $get = self::$app->request('GET', '/dl/zip-tok?p=album&zip=1');
        $this->assertSame(200, $get['code']);
        foreach (['HEAD' => $head, 'GET' => $get] as $method => $response) {
            $this->assertContains('Content-Disposition: attachment; filename="album.zip"', $response['headers'], "$method names the ZIP file");
        }
    }

    public function testZipOfAnUnlimitedFolderLinkIsNotCounted(): void
    {
        $w = self::$app->work;
        mkdir("$w/media/share/album", 0755, true);
        file_put_contents("$w/media/share/album/a.txt", 'A');
        $this->share('zip-tok', "$w/media/share");

        self::$app->request('GET', '/dl/zip-tok?p=album&zip=1');

        $this->assertSame(0, (int)self::$app->db()->query("SELECT download_count FROM links WHERE token = 'zip-tok'")->fetchColumn());
    }

    public function testZipKeepsASymlinkThatStaysInTheShareOrGoesToTheNvmeTier(): void
    {
        $w = self::$app->work;
        mkdir("$w/nvme");
        file_put_contents("$w/nvme/tiered.txt", 'ON NVME');
        self::$app->setConfig("define('NVME_PATH', '$w/nvme');\n");
        $dir = "$w/media/share/album";
        mkdir("$dir/sub", 0755, true);
        file_put_contents("$dir/sub/inside.txt", 'INSIDE');
        symlink("$w/nvme/tiered.txt", "$dir/tiered.txt");
        symlink($dir, "$dir/sub/loop");
        $this->share('zip-tok', "$w/media/share");

        $r = self::$app->request('GET', '/dl/zip-tok?p=album&zip=1');
        $names = $this->zipEntries($r['body']);

        $this->assertSame('ON NVME', $this->zipContents['album/tiered.txt']);
        $this->assertSame('INSIDE', $this->zipContents['album/sub/inside.txt']);
        $this->assertSame(['album/sub/', 'album/sub/inside.txt', 'album/tiered.txt'], $names, 'a symlink loop must not be walked again');
    }

    public function testLinkRootReplacedByASymlinkOutsideTheLibraryIsRefused(): void
    {
        $w = self::$app->work;
        mkdir("$w/other");
        file_put_contents("$w/other/secret.txt", 'NOT YOURS');
        mkdir("$w/media/share/dir");
        file_put_contents("$w/media/share/dir/mine.txt", 'MINE');
        $this->share('swap-tok', "$w/media/share/dir");

        ComicFixtures::rmrf("$w/media/share/dir");
        symlink("$w/other", "$w/media/share/dir");
        $after = self::$app->request('GET', '/dl/swap-tok?p=secret.txt');

        $this->assertSame(403, $after['code']);
        $this->assertStringNotContainsString('NOT YOURS', $after['body']);
    }

    public function testFileLinkReplacedByASymlinkToAFileOutsideTheLibraryIsRefused(): void
    {
        $w = self::$app->work;
        file_put_contents("$w/other.txt", 'NOT YOURS');
        file_put_contents("$w/media/share/f.txt", 'MINE');
        $this->share('swap-tok', "$w/media/share/f.txt", 'file');

        unlink("$w/media/share/f.txt");
        symlink("$w/other.txt", "$w/media/share/f.txt");
        $after = self::$app->request('GET', '/dl/swap-tok');

        $this->assertSame(403, $after['code']);
        $this->assertStringNotContainsString('NOT YOURS', $after['body']);
    }

    public function testZipOverTheEntryCapIsRefusedWith413(): void
    {
        $w = self::$app->work;
        self::$app->setConfig($this->baseConfig() . "define('MAX_ZIP_FILES', 2);\n");
        mkdir("$w/media/share/album", 0755, true);
        foreach (['a', 'b', 'c'] as $name) file_put_contents("$w/media/share/album/$name.txt", $name);
        $this->share('zip-tok', "$w/media/share");

        $r = self::$app->request('GET', '/dl/zip-tok?p=album&zip=1');

        $this->assertSame(413, $r['code']);
    }

    public function testZipAtTheEntryCapStillWorks(): void
    {
        $w = self::$app->work;
        self::$app->setConfig($this->baseConfig() . "define('MAX_ZIP_FILES', 2);\n");
        mkdir("$w/media/share/album", 0755, true);
        foreach (['a', 'b'] as $name) file_put_contents("$w/media/share/album/$name.txt", $name);
        $this->share('zip-tok', "$w/media/share");

        $r = self::$app->request('GET', '/dl/zip-tok?p=album&zip=1');

        $this->assertSame(['album/a.txt', 'album/b.txt'], $this->zipEntries($r['body']));
    }

    public function testZipWaitsForAStreamSlotBeforeWalkingTheTree(): void
    {
        $w = self::$app->work;
        self::$app->setConfig($this->baseConfig() . "define('MAX_ZIP_SIZE', 1);\n");
        mkdir("$w/media/share/album", 0755, true);
        file_put_contents("$w/media/share/album/big.txt", 'more than one byte');
        $this->share('zip-tok', "$w/media/share");
        $held = [];
        for ($i = 1; $i <= 3; $i++) {
            $fp = fopen("$w/sharebox_stream_slot_$i.lock", 'c');
            $this->assertTrue(flock($fp, LOCK_EX | LOCK_NB));
            $held[] = $fp;
        }

        // The slot wait is 15 s, longer than the harness client's own timeout.
        $code = (int)shell_exec('curl -s -m 40 -o /dev/null -w "%{http_code}" ' . escapeshellarg(self::$app->url('/dl/zip-tok?p=album&zip=1')));
        foreach ($held as $fp) fclose($fp);

        $this->assertSame(503, $code, 'a saturated server must refuse before it walks the tree');
    }

    public function testNulByteInThePathIsRefusedWith403(): void
    {
        $w = self::$app->work;
        $this->share('nul-tok', "$w/media/share");

        $r = self::$app->request('GET', '/dl/nul-tok?p=..%00/etc/passwd');
        $plain = self::$app->request('GET', '/dl/nul-tok?p=a%00b');

        $this->assertSame(403, $r['code']);
        $this->assertSame(403, $plain['code']);
    }

    public function testZipOfAFolderWhoseNameStartsWithADash(): void
    {
        $w = self::$app->work;
        mkdir("$w/media/share/-T", 0755, true);
        file_put_contents("$w/media/share/-T/a.txt", 'A');
        $this->share('zip-tok', "$w/media/share");

        $r = self::$app->request('GET', '/dl/zip-tok?p=' . rawurlencode('-T') . '&zip=1');

        $this->assertSame(['-T/a.txt'], $this->zipEntries($r['body']));
    }

    public function testZipOfAFolderWithNothingToArchiveIs404(): void
    {
        $w = self::$app->work;
        mkdir("$w/media/share/empty", 0755, true);
        file_put_contents("$w/secret.txt", 'TOP SECRET');
        symlink("$w/secret.txt", "$w/media/share/empty/leak.txt");
        $this->share('zip-tok', "$w/media/share");

        $r = self::$app->request('GET', '/dl/zip-tok?p=empty&zip=1');

        $this->assertSame(404, $r['code']);
        $this->assertNotSame('application/zip', AppHttpHarness::header($r, 'Content-Type'));
    }

    public function testZipKeepsAnEmptySubfolder(): void
    {
        $w = self::$app->work;
        mkdir("$w/media/share/album/empty", 0755, true);
        file_put_contents("$w/media/share/album/a.txt", 'A');
        mkdir("$w/media/share/onlyempty/inner", 0755, true);
        $this->share('zip-tok', "$w/media/share");

        $names = $this->zipEntries(self::$app->request('GET', '/dl/zip-tok?p=album&zip=1')['body']);
        $this->assertSame(['album/a.txt', 'album/empty/'], $names);
        $this->assertSame(['onlyempty/inner/'], $this->zipEntries(self::$app->request('GET', '/dl/zip-tok?p=onlyempty&zip=1')['body']));
    }

    public function testZipSkipsMetaFiles(): void
    {
        $w = self::$app->work;
        $dir = "$w/media/share/album";
        mkdir($dir, 0755, true);
        file_put_contents("$dir/a.txt", 'A');
        file_put_contents("$dir/a.txt.meta", 'M');
        $this->share('zip-tok', "$w/media/share");

        $r = self::$app->request('GET', '/dl/zip-tok?p=album&zip=1');

        $this->assertSame(['album/a.txt'], $this->zipEntries($r['body']));
    }

    public function testZipFileNameWithANewlineCannotAddALineToTheFileList(): void
    {
        $w = self::$app->work;
        file_put_contents("$w/media/secret.txt", 'NEXT TO THE SHARE');
        file_put_contents("$w/media/share/a.txt", 'A');
        file_put_contents("$w/media/share/b\nsecret.txt", 'B');
        $this->share('zip-tok', "$w/media/share");

        $r = self::$app->request('GET', '/dl/zip-tok?zip=1');

        $this->assertSame(['share/a.txt'], $this->zipEntries($r['body']));
        $this->assertStringNotContainsString('NEXT TO THE SHARE', implode('', $this->zipContents));
    }

    /** @return array<string,array{0:string}> */
    public static function exemptionLookalikes(): array
    {
        return [
            'seg on a native stream' => ['stream=1&seg=x'],
            'slotcheck on a native stream' => ['stream=1&slotcheck=1'],
            'p=0 is the file itself' => ['p=0&stream=1'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('exemptionLookalikes')]
    public function testNoParameterTrickServesALimitedStreamUncounted(string $query): void
    {
        $video = self::$app->work . '/media/share/film.mp4';
        $this->makeVideo($video);
        $this->share('trick-tok', $video, 'file', 1);

        $r = self::$app->request('GET', "/dl/trick-tok?$query");

        $this->assertSame(1, $this->downloadCount('trick-tok'), "HTTP {$r['code']}");
        $this->assertSame(410, self::$app->request('GET', '/dl/trick-tok?stream=1')['code']);
    }

    public function testCountedViewerKeepsPlayerSubtitlesAndThumbsOnceTheLimitIsReached(): void
    {
        $video = self::$app->work . '/media/share/film.mkv';
        $this->makeSubtitledVideo($video);
        $this->share('spent-tok', $video, 'file', 1);
        $cookie = AppHttpHarness::cookieFrom(self::$app->request('GET', '/dl/spent-tok?stream=1'));
        $this->assertNotNull($cookie);
        $this->assertSame(1, $this->downloadCount('spent-tok'));

        foreach (['play=1', 'probe=1', 'subtitle=0', 'keyframe_thumb=0.2', 'keyframe=1&mode=remux', 'stream=1'] as $query) {
            $this->assertSame(200, self::$app->request('GET', "/dl/spent-tok?$query", ['Cookie' => $cookie])['code'], $query);
            $this->assertSame(410, self::$app->request('GET', "/dl/spent-tok?$query")['code'], "new viewer: $query");
        }
        $this->assertSame(410, self::$app->request('GET', '/dl/spent-tok', ['Cookie' => $cookie])['code'], 'a plain download stays counted');
    }

    public function testHlsStartWaitingOnTheLockOfARefusedRequestStartsInAFreshDirectory(): void
    {
        $video = self::$app->work . '/media/share/film.mp4';
        $this->makeVideo($video);
        $this->share('race-tok', $video, 'file');
        $real = realpath($video);
        $hlsDir = self::$app->work . '/hls_cache/hls_' . md5($real . '|' . filemtime($real) . '|720|0|-1|0|none');
        mkdir($hlsDir, 0755, true);
        $lock = fopen("$hlsDir/.startup.lock", 'c');
        flock($lock, LOCK_EX);
        $inode = fileinode("$hlsDir/.startup.lock");

        // The request below queues on the lock, as one arriving while a refused request still holds it.
        file_put_contents(self::$bin . '/hang', '2');
        $curl = proc_open('exec curl -s -m 15 -o /dev/null ' . escapeshellarg(self::$app->url('/dl/race-tok?stream=hls')),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
        for ($i = 0; $i < 100 && !preg_match('/->.*:' . $inode . ' /', (string)file_get_contents('/proc/locks')); $i++) usleep(50000);
        $this->assertMatchesRegularExpression('/->.*:' . $inode . ' /', (string)file_get_contents('/proc/locks'), 'the request never queued');

        // What the shutdown of the refused request does.
        unlink("$hlsDir/.startup.lock");
        rmdir($hlsDir);
        flock($lock, LOCK_UN); // not just fclose: curl inherited the descriptor and would keep the lock
        fclose($lock);
        proc_close($curl);

        $this->assertStringContainsString('-f hls', $this->spawned('ffmpeg'));
        $this->assertNotEmpty(glob(self::$app->work . '/hls_cache/hls_*/ffmpeg.pid'), 'ffmpeg was started into a directory that no longer exists');
    }

    public function testHlsStartDoesNotRunAlongsideARequestHoldingTheRecreatedLock(): void
    {
        $video = self::$app->work . '/media/share/film.mp4';
        $this->makeVideo($video);
        $this->share('race-tok', $video, 'file');
        $real = realpath($video);
        $hlsDir = self::$app->work . '/hls_cache/hls_' . md5($real . '|' . filemtime($real) . '|720|0|-1|0|none');
        mkdir($hlsDir, 0755, true);
        $oldLock = fopen("$hlsDir/.startup.lock", 'c');
        flock($oldLock, LOCK_EX);
        $oldInode = fileinode("$hlsDir/.startup.lock");
        $queued = fn(int $inode) => (bool)preg_match('/->.*:' . $inode . ' /', (string)file_get_contents('/proc/locks'));

        // B queues on the old lock.
        file_put_contents(self::$bin . '/hang', '2');
        $curl = proc_open('exec curl -s -m 15 -o /dev/null ' . escapeshellarg(self::$app->url('/dl/race-tok?stream=hls')),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
        for ($i = 0; $i < 100 && !$queued($oldInode); $i++) usleep(50000);
        $this->assertTrue($queued($oldInode), 'the request never queued');

        // The refused request cleans up, then C creates the directory again and holds the new lock.
        unlink("$hlsDir/.startup.lock");
        rmdir($hlsDir);
        mkdir($hlsDir, 0755, true);
        $newLock = fopen("$hlsDir/.startup.lock", 'c');
        flock($newLock, LOCK_EX);
        $newInode = fileinode("$hlsDir/.startup.lock");
        flock($oldLock, LOCK_UN);
        fclose($oldLock);

        // B wakes on the deleted file: it must queue behind C, not start next to it.
        for ($i = 0; $i < 100 && !$queued($newInode) && $this->spawned('ffmpeg') === ''; $i++) usleep(50000);
        $startedWhileCHolds = $this->spawned('ffmpeg') !== '';
        flock($newLock, LOCK_UN);
        fclose($newLock);
        proc_close($curl);

        $this->assertFalse($startedWhileCHolds, 'ffmpeg started while another request held the startup lock');
        $this->assertStringContainsString('-f hls', $this->spawned('ffmpeg'), 'B starts once C let go');
    }
}
