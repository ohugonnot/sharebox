<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../functions.php';

/**
 * Pure logic of the remux start: where a copied-video stream asked at time T really begins.
 * (The ffmpeg side of it is in RemuxSyncFfmpegTest.)
 */
class RemuxStartInfoTest extends TestCase
{
    /** Packet list as ffprobe prints it for a Matroska file: no dts on the keyframe, 25 fps, 2 B-frames. */
    private function mkv(float $startTime = -0.005, string $fmt = 'matroska,webm', int $hasB = 2): array
    {
        $k = fn(float $pts, ?float $dts = null) => ['pts_time' => sprintf('%.6f', $pts), 'flags' => 'K__'] + ($dts === null ? [] : ['dts_time' => sprintf('%.6f', $dts)]);
        $d = fn(float $pts, float $dts) => ['pts_time' => sprintf('%.6f', $pts), 'dts_time' => sprintf('%.6f', $dts), 'flags' => '___'];
        return [
            'format' => ['start_time' => (string)$startTime, 'format_name' => $fmt],
            'streams' => [['has_b_frames' => $hasB, 'avg_frame_rate' => '25/1']],
            'packets' => [$k(10.0), $d(10.16, 10.0), $d(10.08, 10.04), $k(20.0), $d(20.04, 20.0), $k(30.0)],
        ];
    }

    public function testPreviousAndNextKeyframeInPlayerTime(): void
    {
        $i = remux_parse_start_info($this->mkv(-0.005), 15.0);
        $this->assertSame(10.005, $i['prev']);   // pts 10.000 - start_time(-0.005)
        $this->assertSame(20.005, $i['next']);
    }

    public function testDelayFromHasBFramesWhenKeyframeHasNoDts(): void
    {
        $i = remux_parse_start_info($this->mkv(), 15.0);
        $this->assertSame(0.08, $i['delay']);                  // 2 B-frames / 25 fps
        $this->assertSame(round(10.005 - 0.08, 4), $i['offsetPrev']);
    }

    public function testDelayFromDtsWhenPresent(): void
    {
        $j = $this->mkv();
        $j['packets'][0]['dts_time'] = '9.920000';             // MP4-style: dts known
        $j['streams'][0]['has_b_frames'] = 0;
        $i = remux_parse_start_info($j, 15.0);
        $this->assertSame(0.08, $i['delay']);
    }

    public function testNoBFramesMeansNoDelay(): void
    {
        $i = remux_parse_start_info($this->mkv(0.0, 'matroska,webm', 0), 15.0);
        $this->assertSame(0.0, $i['delay']);
        $this->assertSame($i['prev'], $i['offsetPrev']);
    }

    public function testMatroskaWithBFramesGetsTheThreeTwentyThirdsMargin(): void
    {
        $i = remux_parse_start_info($this->mkv(0.0), 15.0);
        $this->assertEqualsWithDelta(10.0 + 3 / 23 + 0.006, $i['ss'], 0.0006);
    }

    public function testMp4GetsNoLargeMargin(): void
    {
        $this->assertEqualsWithDelta(0.002, remux_seek_margin('mov,mp4,m4a,3gp,3g2,mj2', 2), 1e-9);
        $this->assertEqualsWithDelta(0.002, remux_seek_margin('matroska,webm', 0), 1e-9);
        $this->assertEqualsWithDelta(3 / 23 + 0.006, remux_seek_margin('matroska,webm', 1), 1e-9);
        $this->assertEqualsWithDelta(3 / 23 + 0.006, remux_seek_margin('webm', 2), 1e-9);
    }

    public function testIdempotentOnTheKeyframeItself(): void
    {
        $j = $this->mkv(-0.005);
        $first = remux_parse_start_info($j, 15.0);
        $again = remux_parse_start_info($j, $first['prev']);      // what the stream handler does
        $this->assertSame($first['prev'], $again['prev']);
        $this->assertSame($first['ss'], $again['ss']);
        // and with the 3-decimal rounding the player sends
        $rounded = remux_parse_start_info($j, round($first['prev'], 3));
        $this->assertSame($first['prev'], $rounded['prev']);
    }

    /** A real start_time gives pts that are not whole milliseconds (-6.7 ms...): the player sends the keyframe back rounded
     * to the millisecond, which can be below the keyframe. Without the 1 ms of slack the server would start on the keyframe before. */
    public function testKeyframeWithSubMillisecondPtsIsFoundFromTheRoundedValue(): void
    {
        $j = $this->mkv(-0.0067);
        $j['packets'] = [
            ['pts_time' => '10.000400', 'flags' => 'K__'], ['pts_time' => '20.000400', 'flags' => 'K__'], ['pts_time' => '30.000400', 'flags' => 'K__'],
        ];
        $first = remux_parse_start_info($j, 25.0);
        $this->assertSame(20.0071, $first['prev']);                         // 20.0004 + 0.0067
        $again = remux_parse_start_info($j, round($first['prev'], 3));       // 20.007 < 20.0071
        $this->assertSame($first['prev'], $again['prev'], 'the keyframe asked back rounded is still the same keyframe');
        $this->assertSame($first['ss'], $again['ss']);
    }

    public function testJustBeforeAKeyframeStaysOnThePreviousOne(): void
    {
        $i = remux_parse_start_info($this->mkv(0.0), 19.99);
        $this->assertSame(10.0, $i['prev']);
        $this->assertSame(20.0, $i['next']);
    }

    public function testNoKeyframeAtOrBeforeTAndNoneNearbyIsUnknown(): void
    {
        $this->assertNull(remux_parse_start_info($this->mkv(0.0), 5.0));       // first keyframe at 10 s: not "close"
        $j = $this->mkv(0.0); $j['packets'] = [];
        $this->assertNull(remux_parse_start_info($j, 5.0));
    }

    public function testTSlightlyBeforeTheFirstKeyframeUsesIt(): void
    {
        $j = $this->mkv(-0.005);                                   // first keyframe at 10.005 player time
        $j['packets'][0]['pts_time'] = '0.000000';                // file starting at 0.000 with start_time -0.005
        $i = remux_parse_start_info($j, 0.0);
        $this->assertSame(0.005, $i['prev']);
        $this->assertSame(20.005, $i['next']);
    }

    public function testNegativeAndLargeStartTimes(): void
    {
        $i = remux_parse_start_info($this->mkv(-0.007), 15.0);
        $this->assertSame(10.007, $i['prev']);
        $big = $this->mkv(600.0);
        foreach ($big['packets'] as &$p) $p['pts_time'] = sprintf('%.6f', (float)$p['pts_time'] + 600.0);
        unset($p);
        $i = remux_parse_start_info($big, 15.0);
        $this->assertSame(10.0, $i['prev']);                       // player time, not file time
        $this->assertSame(20.0, $i['next']);
    }

    public function testLastKeyframeHasNoNext(): void
    {
        $i = remux_parse_start_info($this->mkv(0.0), 35.0);
        $this->assertSame(30.0, $i['prev']);
        $this->assertNull($i['next']);
        $this->assertNull($i['offsetNext']);
    }

    public function testKeyframeListIsReadWhateverTheOrderOfThePackets(): void
    {
        $j = $this->mkv(0.0);
        $j['packets'] = array_reverse($j['packets']);              // decode order is not time order
        $i = remux_parse_start_info($j, 25.0);
        $this->assertSame(20.0, $i['prev']);
        $this->assertSame(30.0, $i['next']);
    }

    // ── Reordering the container does not declare (Eyeshield 21 Kai): repair mode ───────────────────────────────

    /**
     * Window of a Matroska file as `ffprobe -strict:v strict` prints it for H.264 whose SPS declares no reordering and
     * whose start holds no B-frame: has_b_frames = D (the level's bound), packets in decode order (I P B B B pattern, the
     * middle B is a reference), the first D packets carry no dts, the next ones the sorted pts delayed by D packets.
     * Times are whole ticks of the stream's time base, like Matroska's.
     * @return array<string,mixed>
     */
    private function nobr(int $D = 15, int $n = 24, int $d = 1, string $tb = '1/1000', int $frames = 300, float $first = 20.0, string $fmt = 'matroska,webm', string $pattern = 'bf3', bool $tight = false): array
    {
        $tickRate = (int)explode('/', $tb)[1];
        // $tight: frames 100..139 are 30 ms apart whatever the cadence (a burst tighter than the nominal period)
        $tick = function (int $i) use ($first, $tickRate, $d, $n, $tight): int {
            $t = (int)round($first * $tickRate) + (int)round($i * $d * $tickRate / $n);
            return $tight && $i >= 100 ? $t - (int)round(max(0, min($i, 140) - 100) * ($d / $n - 0.030) * $tickRate) : $t;
        };
        $order = [0];
        if ($pattern === 'pyr16') {
            for ($g = 1; $g * 16 < $frames; $g++) foreach ([16, 8, 4, 2, 1, 3, 6, 5, 7, 12, 10, 9, 11, 14, 13, 15] as $o) $order[] = 16 * ($g - 1) + $o;
        } else {
            for ($g = 1; $g * 4 < $frames; $g++) array_push($order, 4 * $g, 4 * $g - 2, 4 * $g - 3, 4 * $g - 1);
        }
        $ptsTicks = array_map($tick, $order);
        $sorted = $ptsTicks;
        sort($sorted);
        $fmtT = fn(int $t) => sprintf('%.6f', $t / $tickRate);
        $packets = [];
        foreach ($ptsTicks as $k => $t) {
            $p = ['pts_time' => $fmtT($t), 'flags' => $order[$k] % 48 === 0 ? 'K__' : '___'];
            if ($k >= $D) $p['dts_time'] = $fmtT($sorted[$k - $D]);
            $packets[] = $p;
        }
        return [
            'format' => ['start_time' => sprintf('%.6f', $first), 'format_name' => $fmt],
            'streams' => [['has_b_frames' => $D, 'avg_frame_rate' => "$n/$d", 'r_frame_rate' => "$n/$d", 'time_base' => $tb]],
            'packets' => $packets,
        ];
    }

    public function testEyeshieldLikeWindowIsRepairedWithAFourFramesDelay(): void
    {
        $j = $this->nobr(15, 24, 1);
        $i = remux_parse_start_info($j, 5.0);
        $this->assertNotNull($i);
        $this->assertSame('fix', $i['reorder']);
        $this->assertSame(458, $i['dtsShift']);
        $this->assertSame('1/1000', $i['tb']);
        $this->assertSame(0.167, $i['delay']);
        $this->assertSame(round($i['prev'] - 0.167, 4), $i['offsetPrev']);
        $this->assertEqualsWithDelta($i['prev'] + 3 / 23 + 0.006, $i['ss'], 0.0006);
        $this->assertSame(round($i['next'] - 0.167, 4), $i['offsetNext'], 'the same delay for the next keyframe');
    }

    /** @return array<string, array{int,int,int,int,int,float}> D, n, d, shift, delay in ms */
    public static function cadences(): array
    {
        $o = [];
        foreach ([[9, 24, 1, 208, 0.167], [15, 24, 1, 458, 0.167], [9, 24000, 1001, 208, 0.167], [15, 24000, 1001, 458, 0.168],
                  [9, 25, 1, 200, 0.16], [15, 25, 1, 440, 0.16], [9, 30000, 1001, 166, 0.134], [15, 30000, 1001, 367, 0.134],
                  [9, 30, 1, 166, 0.134], [15, 30, 1, 366, 0.134], [9, 60, 1, 83, 0.067], [15, 60, 1, 183, 0.067]] as $c) {
            $o["D={$c[0]} {$c[1]}/{$c[2]}"] = $c;
        }
        return $o;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cadences')]
    public function testShiftAndDelayForEveryCadence(int $D, int $n, int $d, int $shift, float $delay): void
    {
        $i = remux_parse_start_info($this->nobr($D, $n, $d), 5.0, $why);
        $this->assertNotNull($i, (string)$why);
        $this->assertSame('fix', $i['reorder']);
        $this->assertSame($shift, $i['dtsShift']);
        $this->assertSame($delay, $i['delay']);
    }

    public function testDelayIsRoundedUpToTheMillisecond(): void
    {
        // 23.976 i/s, D = 15 at 90 kHz: 56306 - 41291 = 15015 ticks = 166.83 ms, rounded up to 167 (1/1000 gives 168 by tick rounding).
        $i = remux_parse_start_info($this->nobr(15, 24000, 1001, '1/90000'), 5.0, $why);
        $this->assertNotNull($i, (string)$why);
        $this->assertSame(0.167, $i['delay']);
        $this->assertGreaterThanOrEqual(4 * 1001 / 24000 - 1e-9, $i['delay'], 'never below the real delay');
    }

    /** @return array<string, array{int,string,int,int}> D, format, expected shift... */
    public static function noRepair(): array
    {
        return ['D=2 mkv' => [2, 'matroska,webm'], 'D=4 mkv' => [4, 'matroska,webm'], 'D=15 mp4' => [15, 'mov,mp4,m4a,3gp,3g2,mj2'], 'D=15 mpegts' => [15, 'mpegts']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('noRepair')]
    public function testHealthyOrNonMatroskaFilesAreLeftAlone(int $D, string $fmt): void
    {
        $j = $this->nobr($D, 24, 1, '1/1000', 300, 20.0, $fmt);
        $i = remux_parse_start_info($j, 5.0, $why);
        $this->assertNotNull($i, (string)$why);
        $this->assertSame('none', $i['reorder']);
        $this->assertSame(0, $i['dtsShift']);
        // the delay is what the code computed before: pts - dts of the keyframe packet
        $key = null;
        foreach ($j['packets'] as $p) if (str_contains($p['flags'], 'K') && abs((float)$p['pts_time'] - 20.0 - $i['prev']) < 0.0006) $key = $p;
        $this->assertNotNull($key);
        $this->assertSame(round(max(0.0, (float)$key['pts_time'] - (float)($key['dts_time'] ?? (float)$key['pts_time'] - $D / 24)), 4), $i['delay']);
    }

    public function testTheSameFileGivesTheSameDelayWhateverTheWindow(): void
    {
        // a window starting on the first key (no B yet in the real file: here simulated by the same list) and one 20 s later
        $a = remux_parse_start_info($this->nobr(15, 24, 1, '1/1000', 300, 20.0), 5.0);
        $b = remux_parse_start_info($this->nobr(15, 24, 1, '1/1000', 300, 1000.0), 5.0);
        $this->assertNotNull($a);
        $this->assertNotNull($b);
        $this->assertSame($a['delay'], $b['delay']);
        $this->assertSame($a['dtsShift'], $b['dtsShift']);
    }

    /** @return array<string, array{string}> */
    public static function refusals(): array
    {
        return ['unknown cadence 0/0' => ['fps0'], 'cadence out of range' => ['fps200'], 'median interval off the nominal one' => ['cadence'],
                'packet tighter than the shift allows' => ['sim'], 'depth 4 measured' => ['depth4'],
                'no time base' => ['notb'], 'window too short' => ['short']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testRepairIsRefusedWhenItCannotBeGuaranteed(string $case): void
    {
        $j = $this->nobr(15, 24, 1);
        switch ($case) {
            case 'fps0': $j['streams'][0]['avg_frame_rate'] = '0/0'; $reason = 'fps'; break;
            case 'fps200': $j['streams'][0]['avg_frame_rate'] = '200/1'; $reason = 'fps'; break;
            case 'notb': unset($j['streams'][0]['time_base']); $reason = 'timebase'; break;
            case 'short': $j['packets'] = array_slice($j['packets'], 0, 3); $reason = 'window'; break;
            case 'cadence':
                // announced 24/1, really 25 i/s: the median interval is 40 ms, not 41.7
                $j = $this->nobr(15, 25, 1);
                $j['streams'][0]['avg_frame_rate'] = '24/1';
                $reason = 'cadence';
                break;
            case 'sim': $j = $this->nobr(15, 24, 1, '1/1000', 300, 20.0, 'matroska,webm', 'bf3', true); $reason = 'sim'; break;
            case 'depth4': $j = $this->nobr(15, 24, 1, '1/1000', 300, 20.0, 'matroska,webm', 'pyr16'); $reason = 'depth'; break;
            default: $this->fail($case);
        }
        $why = null;
        $this->assertNull(remux_parse_start_info($j, 5.0, $why), "case $case must be refused");
        $this->assertStringContainsString($reason, (string)$why);
    }

    /** A Matroska H.264 that declares its depth (D <= 4, not repaired), the usual x264 one: 25 i/s, I P B B B, depth 2. */
    private function declared(int $D = 2): array
    {
        return $this->nobr($D, 25, 1, '1/1000', 300, 20.0);
    }

    public function testDeclaredMatroskaIsLeftAloneWhenItsCadenceAndDepthAddUp(): void
    {
        $i = remux_parse_start_info($this->declared(), 5.0, $why);
        $this->assertNotNull($i, (string)$why);
        $this->assertSame('none', $i['reorder']);
        $j = $this->declared();
        $j['streams'][0]['avg_frame_rate'] = '0/0';   // unknown cadence outside the repair mode: nothing to compare with, kept
        $this->assertNotNull(remux_parse_start_info($j, 5.0));
    }

    public function testInterlacedFileAnnouncedAtFieldRateIsRefusedWhateverItsDepth(): void
    {
        // 1080i announced 50 i/s whose packets come at 25 i/s (Paul Taylor class): the delay computed from the announced
        // cadence is wrong by 360 ms and so are picture and sound. Unknown: transcode.
        $j = $this->declared();
        $j['streams'][0]['avg_frame_rate'] = '50/1';
        $this->assertNull(remux_parse_start_info($j, 5.0, $why));
        $this->assertSame('cadence', $why);
    }

    public function testNoReorderingMeansTheAnnouncedCadenceDoesNotMatter(): void
    {
        // Lastman S01 BTFX: D = 0 (no B-frame), header says 50/1, packets every 40 ms. The delay is 0 whatever the cadence:
        // refusing it would send a file that remuxes perfectly to the transcoder.
        $j = $this->nobr(0, 25, 1, '1/1000', 300, 20.0, 'matroska,webm', 'bf3');
        $j['streams'][0]['avg_frame_rate'] = '50/1';
        foreach ($j['packets'] as $k => $p) { $j['packets'][$k]['pts_time'] = $p['dts_time'] ?? $p['pts_time']; }
        $i = remux_parse_start_info($j, 5.0, $why);
        $this->assertNotNull($i, (string)$why);
        $this->assertSame(0.0, $i['delay']);
    }

    public function testDepthAboveTheDeclaredOneIsRefusedWhateverTheDeclaredValue(): void
    {
        // the SPS says D = 4 (or less) and the packets need 6: the delay would be short
        $j = $this->nobr(4, 25, 1, '1/1000', 300, 20.0, 'matroska,webm', 'pyr16');   // depth 4 on D = 4: fine
        $this->assertNotNull(remux_parse_start_info($j, 5.0, $why), (string)$why);
        $j = $this->nobr(3, 25, 1, '1/1000', 300, 20.0, 'matroska,webm', 'pyr16');   // depth 4 on D = 3: lying SPS
        $this->assertNull(remux_parse_start_info($j, 5.0, $why));
        $this->assertSame('depth', $why);
    }

    public function testMp4IsNeverRefusedByTheseGuards(): void
    {
        $j = $this->nobr(3, 25, 1, '1/1000', 300, 20.0, 'mov,mp4,m4a,3gp,3g2,mj2', 'pyr16');
        $j['streams'][0]['avg_frame_rate'] = '50/1';
        $this->assertNotNull(remux_parse_start_info($j, 5.0), 'MP4 stores its dts: not concerned');
    }

    public function testStartLookupAsksFfprobeInStrictModeWithTheTimeBase(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../functions.php');
        $this->assertSame(1, preg_match("/function remux_start_lookup.*?\\n}\\n/s", $src, $m));
        $this->assertStringContainsString('-strict:v strict', $m[0]);
        $this->assertStringContainsString('time_base', $m[0]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function modes(): array
    {
        return ['on' => ['on', 'on'], 'optin' => ['optin', 'optin'], 'off' => ['off', 'off'], 'case and spaces' => [' OnIn ', 'off'],
                'garbage' => ['yes', 'off'], 'upper' => ['ON', 'on']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('modes')]
    public function testRemuxModeFromConstant(string $value, string $expected): void
    {
        // Constants cannot be redefined: run a clean PHP process per value.
        $code = 'define("STREAM_REMUX_MODE", ' . var_export($value, true) . '); define("STREAM_LOG", false); require ' . var_export(realpath(__DIR__ . '/../functions.php'), true) . '; echo remux_mode();';
        $this->assertSame($expected, shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code)));
    }

    public function testRemuxModeFallsBackOnTheOldBoolean(): void
    {
        $run = fn(string $defs) => shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($defs . ' define("STREAM_LOG", false); require ' . var_export(realpath(__DIR__ . '/../functions.php'), true) . '; echo remux_mode();'));
        $this->assertSame('on', $run('define("STREAM_REMUX_ENABLED", true);'));
        $this->assertSame('off', $run('define("STREAM_REMUX_ENABLED", false);'));
        $this->assertSame('off', $run(''), 'neither constant: off');
        $this->assertSame('optin', $run('define("STREAM_REMUX_ENABLED", true); define("STREAM_REMUX_MODE", "optin");'), 'MODE wins');
    }

    public function testBitrateCeilingDefault(): void
    {
        $this->assertSame(12000, STREAM_REMUX_MAX_KBPS);
    }

    public function testRemuxCommandShape(): void
    {
        $cmd = buildRemuxCmd('/media/a b.mkv', 1, true, 20.141, '/tmp/x.log', '-t 3');
        $this->assertStringContainsString("-ss '20.141'", $cmd);
        $this->assertStringContainsString("-i '/media/a b.mkv'", $cmd);
        $this->assertStringContainsString('-map 0:v:0 -map 0:a:1', $cmd);
        $this->assertStringContainsString('-c:v copy', $cmd);
        $this->assertStringContainsString('-fps_mode passthrough', $cmd);
        $this->assertStringContainsString('-map_chapters -1', $cmd);
        $this->assertStringContainsString('-t 3 -f mp4', $cmd);
        $this->assertStringContainsString('aresample=', $cmd);
        $this->assertStringNotContainsString(' -ss ', buildRemuxCmd('/m/a.mkv', 0, true, null, '/tmp/x.log'), 'no -ss when starting at the beginning');
        $this->assertStringContainsString('-map 0:v:0 -an', buildRemuxCmd('/m/a.mkv', 0, false, null, '/tmp/x.log'));
    }
}
