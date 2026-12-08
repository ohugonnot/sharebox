<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../functions.php';

/**
 * H.264 in Matroska whose SPS declares no reordering and whose first second holds no B-frame (Eyeshield 21 Kai, Voukoder):
 * ffmpeg reads has_b_frames=0, the demuxer guesses dts = pts, and a plain copy glues frames together (one in five lost in a
 * browser). Fixtures made on the fly by tools/remux-recette/fixtures.py (x264, then the SPS rewritten by sps_nobr.py): no file
 * of the library is ever versioned. The oracle looks at the intervals between the frames of what the remux really produces.
 * Meant for every ffmpeg that ships with the app (host 7.1, Docker image 9.1). Skipped without ffmpeg/libx264/python3, so not on the image itself, which has no python3.
 */
#[Group('ffmpeg')]
class RemuxReorderFfmpegTest extends TestCase
{
    private static string $work = '';
    /** @var array<string,string> */
    private static array $fx = [];
    private const REPAIRED = ['nobr_24', 'nobr_23976', 'nobr_25', 'nobr_2997', 'nobr_30', 'nobr_60', 'nobr_bf8', 'nobr_open'];
    private const HEALTHY = ['g10_b', 'g10_nob', 'g10_open', 'f23976', 'f60', 'g10_b_mp4', 'g2_b'];

    private static function sh(string $cmd): string
    {
        return (string)shell_exec($cmd . ' 2>/dev/null');
    }

    public static function setUpBeforeClass(): void
    {
        if (!preg_match('/libx264/', self::sh('ffmpeg -hide_banner -encoders')) || self::sh('ffprobe -version') === '' || self::sh('python3 --version') === '') {
            self::markTestSkipped('ffmpeg with libx264, ffprobe and python3 are needed');
        }
        self::$work = sys_get_temp_dir() . '/sb_remuxreorder_' . bin2hex(random_bytes(5));
        mkdir(self::$work, 0755, true);
        $fixtures = escapeshellarg(realpath(__DIR__ . '/../tools/remux-recette/fixtures.py'));
        $names = array_merge(self::REPAIRED, ['nobr_mp4', 'nobr_vfr', 'nobr_fast', 'g10_fast', 'nobr_late'], self::HEALTHY);
        self::sh('python3 ' . $fixtures . ' ' . escapeshellarg(self::$work) . ' ' . implode(' ', $names) . ' --dur 16');
        foreach ($names as $n) {
            foreach (['mkv', 'mp4'] as $ext) if (is_file(self::$work . "/$n.$ext")) self::$fx[$n] = self::$work . "/$n.$ext";
        }
        if (!isset(self::$fx['nobr_24'])) self::markTestSkipped('could not build the fixtures');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$work !== '' && str_starts_with(self::$work, sys_get_temp_dir() . '/sb_remuxreorder_')) {
            shell_exec('rm -rf -- ' . escapeshellarg(self::$work));
        }
    }

    /** @return array<string,mixed> */
    private static function ffprobeJson(string $args, string $file, string $pre = ''): array
    {
        $j = json_decode(self::sh('ffprobe -v error ' . $pre . ' ' . $args . ' -of json ' . escapeshellarg($file)), true);
        return is_array($j) ? $j : [];
    }

    /**
     * The oracle: sorted pts of the frames, intervals against the nominal period. $tail intervals at the end are left out
     * (a `-t` cut is made in dts order: the last frames of the display order are missing) and the first $lead too (an open GOP
     * starts with the leading B-frames of the previous GOP, which a copy shows with their own pts).
     * @return array{frames:int, glued:int, holes:int, normal:int, dtsOverPts:int}
     */
    private static function oracle(string $file, float $fps, int $tail = 8, int $lead = 1): array
    {
        $j = self::ffprobeJson('-select_streams v:0 -show_entries packet=pts_time,dts_time', $file);
        $pts = [];
        $bad = 0;
        foreach ($j['packets'] ?? [] as $p) {
            if (!isset($p['pts_time'])) continue;
            $pts[] = (float)$p['pts_time'];
            if (isset($p['dts_time']) && (float)$p['dts_time'] > (float)$p['pts_time'] + 1e-9) $bad++;
        }
        sort($pts);
        $d = [];
        for ($i = 1; $i < count($pts); $i++) $d[] = $pts[$i] - $pts[$i - 1];
        $d = array_slice($d, $lead, max(0, count($d) - $lead - $tail));
        $fr = 1 / $fps;
        return [
            'frames' => count($pts),
            'glued' => count(array_filter($d, fn($x) => $x < 0.25 * $fr)),
            'holes' => count(array_filter($d, fn($x) => $x > 1.5 * $fr)),
            'normal' => count(array_filter($d, fn($x) => abs($x - $fr) <= 0.0021)),
            'dtsOverPts' => $bad,
        ];
    }

    private static function fpsOf(string $file): float
    {
        $r = self::ffprobeJson('-select_streams v:0 -show_entries stream=avg_frame_rate', $file)['streams'][0]['avg_frame_rate'] ?? '25/1';
        [$n, $d] = array_map('intval', explode('/', $r));
        return $n / max(1, $d);
    }

    /** The stream the handler would serve at $t (t = 0: no start), as a file; null when the start is unknown. */
    private function remuxAt(string $file, float $t, string $out, bool $strictOff = false): ?array
    {
        $info = remux_start_info($file, $t, true);
        if ($info === null) return null;
        $log = self::$work . '/ffmpeg.log';
        $cmd = buildRemuxCmd($file, 0, true, $t > 0 ? $info['ss'] : null, $log, '-t 8', $t > 0 ? $info['offsetPrev'] : null, $info);
        if ($strictOff) $cmd = str_replace(' -strict:v strict', '', $cmd);
        shell_exec($cmd . ' > ' . escapeshellarg($out));
        $this->assertFileExists($out);
        return $info;
    }

    /** What the remux did before this change: a plain copy of the video, no strict, no shift. */
    private function legacyCopy(string $file, ?float $ss, string $out): void
    {
        $seek = $ss !== null ? ' -ss ' . sprintf('%.3f', $ss) : '';
        shell_exec('ffmpeg -nostdin -v error' . $seek . ' -fflags +genpts+discardcorrupt -i ' . escapeshellarg($file) . ' -map 0:v:0 -an -c:v copy -fps_mode passthrough'
            . buildFmp4MuxerArgs() . ' -t 8 -f mp4 -y ' . escapeshellarg($out) . ' 2>/dev/null');
    }

    /** @return array<string, array{string, string}> */
    public static function points(): array
    {
        $o = [];
        foreach (self::REPAIRED as $f) foreach (['zero', 'key', 'mid'] as $p) $o["$f $p"] = [$f, $p];
        return $o;
    }

    private function pointTime(string $name, string $point): float
    {
        return match ($point) { 'zero' => 0.0, 'key' => 4.0, 'mid' => 7.3 };
    }

    // ── the fixture really is the defect, and the sentinel on ffmpeg's behaviour ──

    #[DataProvider('points')]
    public function testFixtureReproducesTheDefectWithTheOldCopy(string $name, string $point): void
    {
        $out = self::$work . "/legacy_$name$point.mp4";
        $t = $this->pointTime($name, $point);
        $info = $t > 0 ? remux_start_info(self::$fx[$name], $t) : null;
        $this->legacyCopy(self::$fx[$name], $t > 0 && $info ? $info['ss'] : null, $out);
        $o = self::oracle($out, self::fpsOf(self::$fx[$name]));
        $this->assertGreaterThanOrEqual(15, $o['glued'], 'the plain copy of this fixture glues frames: ' . json_encode($o));
        @unlink($out);
    }

    public function testFixtureHasNoDeclaredReorderingAndStrictModeFindsTheLevelsBound(): void
    {
        $f = self::$fx['nobr_24'];
        $plain = self::ffprobeJson('-select_streams v:0 -show_entries stream=has_b_frames', $f)['streams'][0]['has_b_frames'] ?? -1;
        $this->assertSame(0, (int)$plain, 'no bitstream_restriction and no B-frame at the start: ffmpeg guesses 0');
        // SENTINEL: the whole repair rests on this behaviour of ffmpeg's H.264 decoder (not a documented option). If a
        // future ffmpeg changes it, this test fails before production does (fallback: setts on the frame number, see the plan).
        $strict = self::ffprobeJson('-select_streams v:0 -show_entries stream=has_b_frames', $f, '-strict:v strict')['streams'][0]['has_b_frames'] ?? -1;
        $this->assertGreaterThanOrEqual(5, (int)$strict, '-strict:v strict makes ffprobe read the level\'s reordering bound, not 0');
    }

    public function testStrictModeKeepsADeclaredDepthAndMp4Dts(): void
    {
        foreach (['g10_b', 'g2_b', 'g10_open'] as $n) {
            $a = self::ffprobeJson('-select_streams v:0 -show_entries stream=has_b_frames', self::$fx[$n])['streams'][0]['has_b_frames'] ?? -1;
            $b = self::ffprobeJson('-select_streams v:0 -show_entries stream=has_b_frames', self::$fx[$n], '-strict:v strict')['streams'][0]['has_b_frames'] ?? -2;
            $this->assertSame($a, $b, "$n declares its depth: strict changes nothing");
        }
    }

    // ── the remux, repaired ──

    #[DataProvider('points')]
    public function testRepairedRemuxHasNoGluedFrameAndNoHole(string $name, string $point): void
    {
        $f = self::$fx[$name];
        $t = $this->pointTime($name, $point);
        $out = self::$work . "/fix_$name$point.mp4";
        $info = $this->remuxAt($f, $t, $out);
        $this->assertNotNull($info, 'start info');
        $this->assertSame('fix', $info['reorder']);
        $o = self::oracle($out, self::fpsOf($f), 8, $name === 'nobr_open' ? 5 : 1);
        $this->assertSame(0, $o['glued'], 'no glued frame: ' . json_encode($o));
        $this->assertSame(0, $o['holes'], 'no hole: ' . json_encode($o));
        $this->assertSame(0, $o['dtsOverPts'], 'dts never above pts');
        $this->assertGreaterThan(100, $o['normal']);
        @unlink($out);
    }

    #[DataProvider('points')]
    public function testRepairedKeyframeIsAtTheAnnouncedDelay(string $name, string $point): void
    {
        $f = self::$fx[$name];
        $t = $this->pointTime($name, $point);
        $out = self::$work . "/dl_$name$point.mp4";
        $info = $this->remuxAt($f, $t, $out);
        $this->assertNotNull($info);
        $j = self::ffprobeJson('-select_streams v:0 -read_intervals %+#1 -show_entries packet=pts_time,flags', $out);
        $this->assertStringContainsString('K', $j['packets'][0]['flags'] ?? '');
        // the first image sits at `delay` (+ the AAC priming the muxer moves everything by, 21.3 ms, measured by level A)
        $this->assertEqualsWithDelta($info['delay'], (float)$j['packets'][0]['pts_time'], 0.0015, "{$name} {$point}: first picture at the announced delay");
        $this->assertLessThanOrEqual(0.2, $info['delay'], 'a four frames delay, not the level\'s 15');
        // the sound has no hole at the head (browsers close it by playing the sound early)
        $ap = self::ffprobeJson('-select_streams a:0 -read_intervals %+#3 -show_entries packet=pts_time', $out)['packets'] ?? [];
        $this->assertGreaterThanOrEqual(3, count($ap));
        // up to 0.1 s of delay (60 i/s: 0.067) the command is the legacy one: the head gap of the healthy files (<= 62 ms), measured harmless
        $this->assertLessThan($info['delay'] > 0.1 ? 0.05 : 0.09, (float)$ap[1]['pts_time'] - (float)$ap[0]['pts_time'], 'sound contiguous from the start');
        @unlink($out);
    }

    public function testNoShiftOnTheMp4WithTheSameDefect(): void
    {
        $f = self::$fx['nobr_mp4'];
        $out = self::$work . '/mp4.mp4';
        $info = $this->remuxAt($f, 7.3, $out);
        $this->assertNotNull($info);
        $this->assertSame('none', $info['reorder'], 'MP4 stores its dts: not concerned');
        $o = self::oracle($out, 24.0);
        $this->assertSame(0, $o['glued']);
        $this->assertSame(0, $o['holes']);
    }

    public function testCadenceTighterThanAnnouncedIsRefusedNotRepaired(): void
    {
        $this->assertNull(remux_start_info(self::$fx['nobr_fast'], 7.3), 'frames 30 % closer than the 25/25 header: unknown, the player transcodes');
        $this->assertNull(remux_start_info(self::$fx['nobr_fast'], 0.0));
        $this->assertSame('cadence', remux_start_lookup(self::$fx['nobr_fast'], 7.3)['refused']);
    }

    public function testDeclaredDepthFileWithPacketsTighterThanItsHeaderIsRefusedToo(): void
    {
        // not a repair case (the SPS declares its depth): the delay from the announced cadence would be wrong, as for 1080i announced 50 i/s with 25 i/s packets
        $this->assertSame('cadence', remux_start_lookup(self::$fx['g10_fast'], 7.3)['refused']);
        $this->assertNull(remux_start_info(self::$fx['g10_fast'], 7.3));
    }

    public function testFirstKeyframeAfterContentZeroIsRepairedWithoutAnOffsetOnTheInput(): void
    {
        // the picture starts 0.3 s after the sound: offsetPrev of the start is positive, so no -itsoffset; frames neither glued nor lost
        $f = self::$fx['nobr_late'];
        $info = remux_start_info($f, 0.0, true);
        $this->assertNotNull($info);
        $this->assertGreaterThan(0.0, $info['offsetPrev']);
        $out = self::$work . '/late.mp4';
        $this->remuxAt($f, 0.0, $out);
        $o = self::oracle($out, 24.0);
        $this->assertSame(0, $o['glued'], json_encode($o));
        $this->assertSame(0, $o['holes'], json_encode($o));
        $cmd = buildRemuxCmd($f, 0, true, null, '/dev/null', '-t 8', null, $info);
        $this->assertStringNotContainsString('-itsoffset', $cmd);
    }

    public function testMissingFramesAreRepairedWithoutGluing(): void
    {
        // one frame in seven missing under a 25/25 header: gaps are real, nothing is glued (a looser cadence breaks nothing)
        $out = self::$work . '/vfr.mp4';
        $this->assertNotNull($this->remuxAt(self::$fx['nobr_vfr'], 7.3, $out));
        $this->assertSame(0, self::oracle($out, 25.0)['glued']);
    }

    // ── healthy files: the stream does not move by one byte ──

    /** @return array<string, array{string}> */
    public static function healthy(): array
    {
        $o = [];
        foreach (self::HEALTHY as $n) $o[$n] = [$n];
        return $o;
    }

    #[DataProvider('healthy')]
    public function testHealthyFilesAreIdenticalWithAndWithoutStrict(string $name): void
    {
        foreach ([0.0, 7.3] as $t) {
            $a = self::$work . "/h_a_$name$t.mp4";
            $b = self::$work . "/h_b_$name$t.mp4";
            $ia = $this->remuxAt(self::$fx[$name], $t, $a);
            $this->assertNotNull($ia);
            $this->assertSame('none', $ia['reorder']);
            $this->remuxAt(self::$fx[$name], $t, $b, true);
            $this->assertSame(md5_file($b), md5_file($a), "$name t=$t: identical stream with and without -strict:v strict");
            @unlink($a);
            @unlink($b);
        }
    }
}
