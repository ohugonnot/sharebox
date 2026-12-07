<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../functions.php';

/**
 * The part of the remux that only ffmpeg can prove: asked at T, the stream begins on the keyframe remux_start_info()
 * announced, and that frame sits at "delay" in the output, so the player's offset (keyframe - delay) is true.
 * ffmpeg backs off 3/23 s from a seek target for demuxers without AVFMT_SEEK_TO_PTS (Matroska), which makes aiming
 * exactly at a keyframe land on the previous one: only these tests guard the margin. Run them on every ffmpeg that
 * ships with the app (host 7.1, Docker image 8.1: see tools/remux-recette/ffmpeg-container).
 * Tiny files (160x90, 20 s); skipped without ffmpeg/libx264.
 */
#[Group('ffmpeg')]
class RemuxSyncFfmpegTest extends TestCase
{
    private static string $work = '';
    /** @var array<string, array{path:string, start:float, keys:list<float>, packets:list<array<string,mixed>>}> */
    private static array $fx = [];

    private static function sh(string $cmd): string
    {
        return (string)shell_exec($cmd . ' 2>/dev/null');
    }

    /** @return array<string, mixed> */
    private static function ffprobeJson(string $args, string $file): array
    {
        $j = json_decode(self::sh('ffprobe -v error ' . $args . ' -of json ' . escapeshellarg($file)), true);
        return is_array($j) ? $j : [];
    }

    public static function setUpBeforeClass(): void
    {
        if (!preg_match('/libx264/', self::sh('ffmpeg -hide_banner -encoders')) || self::sh('ffprobe -version') === '') {
            self::markTestSkipped('ffmpeg with libx264 and ffprobe are needed');
        }
        self::$work = sys_get_temp_dir() . '/sb_remuxsync_' . bin2hex(random_bytes(5));
        mkdir(self::$work, 0755, true);
        $base = 'ffmpeg -nostdin -v error -y -f lavfi -i testsrc2=s=160x90:r=25:d=20 -f lavfi -i "anoisesrc=color=pink:seed=42:amplitude=0.3:sample_rate=48000:duration=20"';
        $x264 = '-c:v libx264 -preset ultrafast -crf 35 -pix_fmt yuv420p -sc_threshold 0 -threads 1';
        $defs = [
            'mkv_b'      => ['ext' => 'mkv', 'v' => "$x264 -bf 3 -g 125 -keyint_min 125", 'a' => '-c:a ac3 -b:a 96k', 'extra' => ''],
            'mkv_nob'    => ['ext' => 'mkv', 'v' => "$x264 -bf 0 -g 125 -keyint_min 125", 'a' => '-c:a ac3 -b:a 96k', 'extra' => ''],
            'mp4_b'      => ['ext' => 'mp4', 'v' => "$x264 -bf 3 -g 125 -keyint_min 125", 'a' => '-c:a aac -b:a 96k', 'extra' => ''],
            'mkv_start5' => ['ext' => 'mkv', 'v' => "$x264 -bf 3 -g 125 -keyint_min 125", 'a' => '-c:a ac3 -b:a 96k', 'extra' => '-output_ts_offset 5'],
            'mkv_kf120'  => ['ext' => 'mkv', 'v' => "$x264 -bf 3 -g 250 -force_key_frames 0,5,5.12,10,10.12,15", 'a' => '-c:a ac3 -b:a 96k', 'extra' => ''],
            'mkv_open'   => ['ext' => 'mkv', 'v' => "$x264 -bf 3 -g 125 -keyint_min 125 -x264-params open-gop=1", 'a' => '-c:a ac3 -b:a 96k', 'extra' => ''],
        ];
        foreach ($defs as $name => $d) {
            $path = self::$work . "/$name." . $d['ext'];
            self::sh("$base {$d['v']} {$d['a']} {$d['extra']} " . escapeshellarg($path));
            if (!is_file($path)) continue;
            $j = self::ffprobeJson('-select_streams v:0 -show_entries format=start_time:packet=pts_time,flags,data_hash -show_data_hash md5', $path);
            $start = (float)($j['format']['start_time'] ?? 0);
            $keys = [];
            foreach ($j['packets'] ?? [] as $p) if (str_contains($p['flags'], 'K')) $keys[] = (float)$p['pts_time'] - $start;
            sort($keys);
            self::$fx[$name] = ['path' => $path, 'start' => $start, 'keys' => $keys, 'packets' => $j['packets'] ?? []];
        }
        if (!self::$fx) self::markTestSkipped('could not build the fixtures');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$work !== '' && str_starts_with(self::$work, sys_get_temp_dir() . '/sb_remuxsync_')) {
            shell_exec('rm -rf -- ' . escapeshellarg(self::$work));
        }
    }

    /** @return array<string, array{string, string}> fixture, point */
    public static function points(): array
    {
        $out = [];
        foreach (['mkv_b', 'mkv_nob', 'mp4_b', 'mkv_start5', 'mkv_kf120', 'mkv_open'] as $f) {
            foreach (['zero', 'on-keyframe', 'keyframe+20ms', 'keyframe-20ms', 'mid-gop', 'near-end'] as $p) $out["$f $p"] = [$f, $p];
        }
        return $out;
    }

    private function pointTime(string $fx, string $point): float
    {
        $keys = self::$fx[$fx]['keys'];
        $k = $keys[1] ?? $keys[0];     // second keyframe (5 s)
        return match ($point) {
            'zero' => 0.0, 'on-keyframe' => $k, 'keyframe+20ms' => $k + 0.02, 'keyframe-20ms' => $k - 0.02,
            'mid-gop' => $k + 2.5, 'near-end' => 19.4,
        };
    }

    /** @return array<string, mixed> first packet of a stream of $file, with its md5 */
    private function firstPacket(string $file, string $stream): array
    {
        $j = self::ffprobeJson("-select_streams $stream -read_intervals %+#1 -show_entries packet=pts_time,dts_time,flags,data_hash -show_data_hash md5", $file);
        return $j['packets'][0] ?? [];
    }

    #[DataProvider('points')]
    public function testStreamBeginsOnTheAnnouncedKeyframe(string $name, string $point): void
    {
        if (!isset(self::$fx[$name])) $this->markTestSkipped("fixture $name not built");
        $fx = self::$fx[$name];
        $t = $this->pointTime($name, $point);
        // Expected keyframe: the last one at or before t (the +1 ms of idempotence aside)
        $expected = $fx['keys'][0];
        foreach ($fx['keys'] as $k) if ($k <= $t + 0.001) $expected = $k;

        $info = remux_start_info($fx['path'], $t, true);
        $this->assertNotNull($info, 'start info');
        $this->assertEqualsWithDelta($expected, $info['prev'], 0.001, "keyframe announced for t=$t");
        // The player asks again with the keyframe itself: same answer (idempotence), and so the stream handler agrees.
        $again = remux_start_info($fx['path'], round($info['prev'], 3));
        $this->assertSame($info['prev'], $again['prev']);
        $this->assertSame($info['ss'], $again['ss']);

        $out = self::$work . '/out_' . md5($name . $point) . '.mp4';
        $log = self::$work . '/ffmpeg.log';
        $cmd = buildRemuxCmd($fx['path'], 0, true, $t > 0 ? $info['ss'] : null, $log, '-t 3', $t > 0 ? $info['offsetPrev'] : null) . ' > ' . escapeshellarg($out);
        shell_exec($cmd);
        $this->assertFileExists($out);

        // 1. the first video packet of the output IS the source packet of the expected keyframe (video is copied)
        $first = $this->firstPacket($out, 'v:0');
        $this->assertNotEmpty($first, 'output has a video packet');
        $src = null;
        foreach ($fx['packets'] as $p) {
            if (abs((float)$p['pts_time'] - $fx['start'] - $info['prev']) < 0.0005 && str_contains($p['flags'], 'K')) { $src = $p; break; }
        }
        $this->assertNotNull($src, 'source keyframe packet found');
        $this->assertSame($src['data_hash'], $first['data_hash'], "first output packet must be the keyframe at {$info['prev']}");

        // 2. that frame sits at "delay" in the output: the player's offset (keyframe - delay) is exact
        $this->assertEqualsWithDelta($info['delay'], (float)$first['pts_time'], 0.001, 'keyframe pts in the output = delay');

        // 3. sound begins right away (no tens of seconds of picture without sound)
        $a = $this->firstPacket($out, 'a:0');
        $this->assertNotEmpty($a, 'output has an audio packet');
        $this->assertLessThan(0.25, (float)$a['pts_time'], 'first sound within 0.25 s of the start');

        // 3b. no hole at the head of the sound (browsers close it by playing the sound early: measured 150 ms)
        $ap = self::ffprobeJson('-select_streams a:0 -read_intervals %+#3 -show_entries packet=pts_time', $out)['packets'] ?? [];
        $this->assertGreaterThanOrEqual(3, count($ap));
        // From the very start the gap is the picture's own B-frame delay (measured harmless in a browser: 18 ms); after a seek there must be none.
        $this->assertLessThan($t > 0 && $info['offsetPrev'] > 0 ? 0.05 : 0.09, (float)$ap[1]['pts_time'] - (float)$ap[0]['pts_time'], 'sound packets are contiguous from the start');

        // 4. the first frame a decoder shows is that keyframe (open GOP: leading frames are dropped, not shown)
        $j = self::ffprobeJson('-select_streams v:0 -read_intervals %+#1 -show_entries frame=pict_type,pts_time', $out);
        $this->assertSame('I', $j['frames'][0]['pict_type'] ?? '?', 'first decoded frame is an I-frame');
        $this->assertEqualsWithDelta($info['delay'], (float)($j['frames'][0]['pts_time'] ?? -1), 0.001, 'first decoded frame at delay');
        @unlink($out);
    }

    /** A GOP longer than the 13 s probe window (20 s GOPs exist): the keyframe before t is 20 s behind the window start. */
    public function testGopLongerThanTheProbeWindow(): void
    {
        $f = self::$work . '/long_gop.mkv';
        self::sh('ffmpeg -nostdin -v error -y -f lavfi -i testsrc2=s=160x90:r=25:d=50 -c:v libx264 -preset ultrafast -crf 40 -pix_fmt yuv420p -bf 2 -g 500 -keyint_min 500 -sc_threshold 0 -threads 1 ' . escapeshellarg($f));
        if (!is_file($f)) $this->markTestSkipped('fixture not built');
        $i = remux_start_info($f, 41.0);
        $this->assertNotNull($i);
        $this->assertEqualsWithDelta(40.0, $i['prev'], 0.01, 'keyframe at 40 s, not the one at 20 s');
        $i = remux_start_info($f, 30.0);
        $this->assertEqualsWithDelta(20.0, $i['prev'], 0.01);
        $i = remux_start_info($f, 49.0);
        $this->assertEqualsWithDelta(40.0, $i['prev'], 0.01);
    }

    /** Keyframes at 0 / 20 / 21 / 41 s: a 20 s GOP with a 1 s one after it. From 25 s to 34 s the next keyframe (41 s) is
     * beyond the 13 s probe window: it used to stay unknown, and a +10 s then went back to 21 s. */
    public function testLongGopStillAnnouncesTheNextKeyframe(): void
    {
        $f = self::$work . '/long_gop_next.mkv';
        self::sh('ffmpeg -nostdin -v error -y -f lavfi -i testsrc2=s=160x90:r=25:d=70 -c:v libx264 -preset ultrafast -crf 40 -pix_fmt yuv420p -bf 2 -g 5000 -keyint_min 5000 -sc_threshold 0 -threads 1 -force_key_frames 0,20,21,41 ' . escapeshellarg($f));
        if (!is_file($f)) $this->markTestSkipped('fixture not built');
        foreach ([25.0, 30.0, 31.0, 34.0, 40.0] as $t) {
            $i = remux_start_info($f, $t, true);
            $this->assertNotNull($i, "t=$t");
            $this->assertEqualsWithDelta(21.0, $i['prev'], 0.01, "t=$t");
            $this->assertNotNull($i['next'], "t=$t: the next keyframe (41 s) must be known, a forward jump would go back to 21 s otherwise");
            $this->assertEqualsWithDelta(41.0, $i['next'], 0.01, "t=$t");
        }
    }

    /** Keyframes at 0 and 50 s only: at t = 50.5 the first window (from the keyframe before t - 1 s, that is 0 s) stops
     * at 13 s, the keyframe at 50 s is not in it. Only widening the window finds it; without it the stream would start at 0. */
    public function testKeyframeFarAfterTheKeyframeBeforeTMinusOneIsFound(): void
    {
        $f = self::$work . '/very_long_gop.mkv';
        self::sh('ffmpeg -nostdin -v error -y -f lavfi -i testsrc2=s=160x90:r=25:d=60 -c:v libx264 -preset ultrafast -crf 40 -pix_fmt yuv420p -bf 2 -g 5000 -keyint_min 5000 -sc_threshold 0 -threads 1 -force_key_frames 0,50 ' . escapeshellarg($f));
        if (!is_file($f)) $this->markTestSkipped('fixture not built');
        foreach ([50.0, 50.5, 55.0] as $t) {
            $i = remux_start_info($f, $t);
            $this->assertNotNull($i, "t=$t");
            $this->assertEqualsWithDelta(50.0, $i['prev'], 0.01, "t=$t: the keyframe at 50 s, not the one at 0 s");
        }
        $this->assertEqualsWithDelta(0.0, remux_start_info($f, 49.0)['prev'], 0.01);
    }

    /** The start lookup has a global budget (several ffprobe of 5 s under one probe slot used to hold it for 20 s). */
    public function testStartLookupStopsAtItsGlobalDeadline(): void
    {
        $fx = self::$fx['mkv_b'] ?? null;
        if ($fx === null) $this->markTestSkipped('fixture not built');
        $this->assertNotNull(remux_start_info($fx['path'], 7.0, true));
        $this->assertNull(remux_start_info($fx['path'], 7.0, true, 0.0), 'no time left: unknown, never a guess');
    }

    /** The transcode path starts at T for real (decoded, exact seek): its offset stays T, which is why the player
     * only applies a keyframe offset to remux. This proves it so nobody "fixes" transcoding by accident. */
    public function testTranscodeStartsAtTNotAtAKeyframe(): void
    {
        $fx = self::$fx['mkv_b'] ?? null;
        if ($fx === null) $this->markTestSkipped('fixture not built');
        $t = 7.3;                                   // mid-GOP: the previous keyframe is at 5 s
        $out = self::$work . '/transcode.mp4';
        $cmd = buildFfmpegInputArgs($fx['path'], ' -ss ' . escapeshellarg(sprintf('%.3f', $t)))
            . ' -map 0:v:0 -map 0:a:0 -c:v libx264 -preset ultrafast -crf 35 -bf 0 -g 25 -c:a aac -t 3'
            . buildFmp4MuxerArgs() . ' -f mp4 -y pipe:1 -loglevel error > ' . escapeshellarg($out) . ' 2>/dev/null';
        shell_exec($cmd);
        $this->assertFileExists($out);
        // The re-encoded first frame must look like the source frame at T (testsrc2 draws a moving pattern and a frame
        // counter), not like the keyframe before (5.0 s): closest of the two by mean absolute difference of 32x18 greys.
        $grey = fn(string $f, string $ss) => (string)shell_exec('ffmpeg -nostdin -v error ' . $ss . ' -i ' . escapeshellarg($f) . ' -frames:v 1 -vf scale=32:18:flags=area,format=gray -f rawvideo - 2>/dev/null');
        $dist = function (string $a, string $b): float {
            $n = min(strlen($a), strlen($b));
            $s = 0;
            for ($i = 0; $i < $n; $i++) $s += abs(ord($a[$i]) - ord($b[$i]));
            return $n > 0 ? $s / $n : INF;
        };
        $got = $grey($out, '');
        $dT = $dist($got, $grey($fx['path'], '-ss 7.3'));
        $dK = $dist($got, $grey($fx['path'], '-ss 5.0'));
        $this->assertLessThan($dK, $dT, 'transcode output starts on the frame at T (dist ' . round($dT, 1) . '), not on the keyframe before (dist ' . round($dK, 1) . ')');
    }
}
