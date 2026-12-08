<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../functions.php';

/**
 * remux_start_info()'s use of ffprobe, with a fake ffprobe in front of the real one on the PATH: what is asked, how often,
 * and how the global budget is spent between two calls. Needs no media file (the fake prints canned JSON or runs the real one).
 */
class RemuxLookupFakeProbeTest extends TestCase
{
    private string $dir = '';
    private string $oldPath = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sb_fakeprobe_' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0755, true);
        $this->oldPath = (string)getenv('PATH');
        putenv('PATH=' . $this->dir . ':' . $this->oldPath);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->oldPath);
        putenv('FAKE_UNTIL');
        if ($this->dir !== '' && str_starts_with($this->dir, sys_get_temp_dir() . '/sb_fakeprobe_')) shell_exec('rm -rf -- ' . escapeshellarg($this->dir));
    }

    /** @param list<array<string,mixed>> $answers canned JSON, one per call (the last one repeats) */
    private function fake(array $answers, float $sleepUntil = 0.0): void
    {
        foreach ($answers as $i => $a) file_put_contents($this->dir . '/out.' . ($i + 1), json_encode($a));
        $script = "#!/bin/sh\necho \"\$*\" >> " . escapeshellarg($this->dir . '/calls.log') . "\n"
            . "n=\$(wc -l < " . escapeshellarg($this->dir . '/calls.log') . ")\n"
            . "[ \"\$n\" -gt " . count($answers) . " ] && n=" . count($answers) . "\n"
            . "if [ -n \"\$FAKE_UNTIL\" ]; then now=\$(date +%s.%N); d=\$(awk -v u=\"\$FAKE_UNTIL\" -v n=\"\$now\" 'BEGIN{printf \"%.6f\", u-n}'); [ \"\${d#-}\" = \"\$d\" ] && sleep \"\$d\"; fi\n"
            . "cat " . escapeshellarg($this->dir) . "/out.\$n\n";
        file_put_contents($this->dir . '/ffprobe', $script);
        chmod($this->dir . '/ffprobe', 0755);
    }

    /** @return list<string> */
    private function calls(): array
    {
        return is_file($this->dir . '/calls.log') ? array_values(array_filter(explode("\n", (string)file_get_contents($this->dir . '/calls.log')))) : [];
    }

    /** @param list<array{float,string}> $packets pts and flags @return array<string,mixed> */
    private function answer(array $packets, float $start = 0.0): array
    {
        return [
            'format' => ['start_time' => (string)$start, 'format_name' => 'matroska,webm'],
            'streams' => [['has_b_frames' => 0, 'avg_frame_rate' => '25/1']],
            'packets' => array_map(fn($p) => ['pts_time' => sprintf('%.6f', $p[0]), 'dts_time' => sprintf('%.6f', $p[0]), 'flags' => $p[1]], $packets),
        ];
    }

    public function testNextKeyframeIsLookedForWithTheLongWindowStartingOnTheKeyframe(): void
    {
        // First window: the keyframe at 21 s and 13 s of delta frames, no keyframe after. Second: the next one at 41 s.
        $this->fake([$this->answer([[21.0, 'K__'], [30.0, '___'], [34.0, '___']]), $this->answer([[21.0, 'K__'], [41.0, 'K__']])]);
        $i = remux_start_info('/dev/null', 25.0, true);
        $this->assertNotNull($i);
        $this->assertEqualsWithDelta(41.0, $i['next'], 0.001);
        $calls = $this->calls();
        $this->assertCount(2, $calls);
        $this->assertStringContainsString('24.000%+13', $calls[0]);
        $this->assertStringContainsString('21.010%+45', $calls[1], 'aimed at the keyframe itself, 45 s window');
    }

    public function testBudgetSpentBetweenTwoFfprobeStopsTheLookup(): void
    {
        // start_time of 5 s: the lookup needs a second ffprobe. The first one ends 20 ms before the budget does:
        // nothing is left for a second call (a `timeout 0` would run it with no limit at all).
        $this->fake([$this->answer([[5.0, 'K__'], [12.0, '___']], 5.0), $this->answer([[5.0, 'K__'], [12.0, '___']], 5.0)]);
        $budget = 1.0;
        putenv('FAKE_UNTIL=' . sprintf('%.3f', microtime(true) + $budget - 0.02));
        $t0 = microtime(true);
        $this->assertNull(remux_start_info('/dev/null', 7.0, false, $budget));
        $this->assertLessThan($budget + 0.5, microtime(true) - $t0);
        $this->assertCount(1, $this->calls(), 'no second ffprobe once the budget is spent');
        $this->assertTrue(remux_start_lookup('/dev/null', 7.0, false, 0.0)['failed'], 'a spent budget is a failure, not "no keyframe"');
    }

    public function testNoKeyframeAnswerIsNotAFailure(): void
    {
        $this->fake([$this->answer([[3.0, '___'], [3.04, '___']])]);
        $r = remux_start_lookup('/dev/null', 0.0);
        $this->assertNull($r['info']);
        $this->assertFalse($r['failed'], 'ffprobe answered: this will not change');
        file_put_contents($this->dir . '/ffprobe', "#!/bin/sh\nexit 1\n");
        $this->assertTrue(remux_start_lookup('/dev/null', 0.0)['failed']);
    }

    /** The second ffprobe (start_time of seconds: aim again) answers nothing: that is a failure, not "no keyframe". */
    public function testSecondFfprobeWithNoAnswerIsAFailure(): void
    {
        file_put_contents($this->dir . '/first.json', json_encode($this->answer([[5.0, 'K__'], [12.0, '___']], 5.0)));
        file_put_contents($this->dir . '/ffprobe', "#!/bin/sh\nif [ -e " . escapeshellarg($this->dir . '/called') . " ]; then exit 1; fi\ntouch " . escapeshellarg($this->dir . '/called') . "\ncat " . escapeshellarg($this->dir . '/first.json') . "\n");
        chmod($this->dir . '/ffprobe', 0755);
        $r = remux_start_lookup('/dev/null', 7.0);
        $this->assertNull($r['info']);
        $this->assertTrue($r['failed'], 'not a permanent "no keyframe": it must not be cached as such');
    }

    public function testEmptyJsonObjectIsNotAnAnswer(): void
    {
        file_put_contents($this->dir . '/ffprobe', "#!/bin/sh\necho '{}'\n");
        chmod($this->dir . '/ffprobe', 0755);
        $this->assertTrue(remux_start_lookup('/dev/null', 0.0)['failed']);
    }

    public function testFfprobeIsAskedInStrictModeWithTheTimeBaseAndCadence(): void
    {
        $this->fake([$this->answer([[3.0, 'K__'], [3.04, '___']])]);
        remux_start_info('/dev/null', 3.5);
        $call = $this->calls()[0] ?? '';
        $this->assertStringContainsString('-strict:v strict', $call, 'the decoder derives the reordering depth from the level when the SPS is silent');
        $this->assertStringContainsString('time_base', $call);
        $this->assertStringContainsString('avg_frame_rate', $call);
        $this->assertSame(1, preg_match('/-strict:v strict .*-i|-strict:v strict/', $call));
    }

    public function testARefusedRepairIsLoggedWithItsReasonAndReportedAsRefusedNotFailed(): void
    {
        $pk = [];
        for ($i = 0; $i < 60; $i++) $pk[] = ['pts_time' => sprintf('%.6f', $i * 0.0417), 'flags' => $i === 0 ? 'K__' : '___'];
        $this->fake([['format' => ['start_time' => '0', 'format_name' => 'matroska,webm'],
                      'streams' => [['has_b_frames' => 15, 'avg_frame_rate' => '0/0', 'time_base' => '1/1000']], 'packets' => $pk]]);
        $r = remux_start_lookup('/dev/null', 0.0);
        $this->assertNull($r['info']);
        $this->assertFalse($r['failed'], 'ffprobe answered: this will not change');
        $this->assertSame('fps', $r['refused']);
    }
}
