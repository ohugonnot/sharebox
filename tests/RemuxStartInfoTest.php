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
