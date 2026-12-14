<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests d'EXÉCUTION des constructeurs d'arguments ffmpeg (functions.php).
 * On APPELLE les fonctions et on vérifie les args produits — contrairement aux
 * anciens tests qui grepaient le code source. Couvre la logique critique de
 * sélection software/GPU, HDR, HLS et l'échappement shell.
 */
class FfmpegBuildersTest extends TestCase
{
    // ── buildFilterGraph ────────────────────────────────────────────────

    public function testFilterGraphDefaultScalesAndMapsAudio(): void
    {
        $f = buildFilterGraph(720, 0);
        $this->assertStringContainsString('scale=-2', $f);
        $this->assertStringContainsString('format=yuv420p', $f);
        $this->assertStringContainsString('[0:a:0]', $f);
        $this->assertStringNotContainsString('overlay', $f); // pas de burn-in sans sous-titre
    }

    public function testFilterGraphBurnSubAddsSubtitleOverlay(): void
    {
        $f = buildFilterGraph(1080, 1, 2);
        $this->assertStringContainsString('[0:s:2]', $f);
        $this->assertStringContainsString('scale2ref', $f);
        $this->assertStringContainsString('overlay', $f);
        $this->assertStringContainsString('[0:a:1]', $f);
    }

    public function testFilterGraphVaapiUsesGpuScaleAndHwupload(): void
    {
        $f = buildFilterGraph(720, 0, -1, 'none', 'vaapi');
        $this->assertStringContainsString('scale_vaapi', $f);
        $this->assertStringContainsString('hwupload', $f);
    }

    public function testFilterGraphHdrUsesTonemap(): void
    {
        $f = buildFilterGraph(1080, 0, -1, 'hdr');
        $this->assertStringContainsString('tonemap', $f);
        $this->assertStringContainsString('zscale', $f);
    }

    // ── buildFfmpegCodecArgs ────────────────────────────────────────────

    public function testCodecArgsSoftwareByDefault(): void
    {
        $a = buildFfmpegCodecArgs();
        $this->assertStringContainsString('-c:v libx264', $a);
        $this->assertStringContainsString('-c:a aac', $a);
    }

    public function testCodecArgsVaapi(): void
    {
        $this->assertStringContainsString('h264_vaapi', buildFfmpegCodecArgs(48, false, false, 'vaapi'));
    }

    public function testCodecArgsNvenc(): void
    {
        $this->assertStringContainsString('h264_nvenc', buildFfmpegCodecArgs(48, false, false, 'nvenc'));
    }

    public function testCodecArgsV4l2m2mUsesExplicitBitrate(): void
    {
        $a = buildFfmpegCodecArgs(48, false, false, 'v4l2m2m');
        $this->assertStringContainsString('h264_v4l2m2m', $a);
        $this->assertStringContainsString('-b:v', $a); // pas de CRF sur Pi → bitrate explicite
    }

    public function testCodecArgsHdrForcesSoftwareEvenWithGpu(): void
    {
        // HDR → tonemapping CPU obligatoire : le GPU demandé doit être ignoré.
        $a = buildFfmpegCodecArgs(48, true, false, 'vaapi');
        $this->assertStringContainsString('libx264', $a);
        $this->assertStringNotContainsString('h264_vaapi', $a);
    }

    public function testCodecArgsHlsForcesKeyframes(): void
    {
        $this->assertStringContainsString('force_key_frames', buildFfmpegCodecArgs(48, false, true));
    }

    // ── buildFfmpegInputArgs ────────────────────────────────────────────

    public function testInputArgsEscapePathAndForceGenpts(): void
    {
        $a = buildFfmpegInputArgs('/media/my movie.mkv');
        $this->assertStringContainsString('+genpts', $a);
        $this->assertSame(1, substr_count($a, ffmpeg_input_guard() . ' -fflags +genpts+discardcorrupt -i '), 'the input is guarded');
        $this->assertStringContainsString("'/media/my movie.mkv'", $a); // escapeshellarg
        $this->assertStringNotContainsString('-hwaccel', $a);
    }

    public function testThreadCapsBoundDecoderAndFiltersExceptForHeavySources(): void
    {
        $a = buildFfmpegInputArgs('/m/a.mkv', ' -ss 120', 'none', ffmpegThreadCaps(false));
        $this->assertMatchesRegularExpression('/ -threads ' . FFMPEG_DECODE_THREADS . ' .* -i /', $a, 'an input option: it must sit before -i');
        $this->assertStringContainsString(' -filter_threads ' . FFMPEG_FILTER_THREADS, $a);
        $this->assertStringContainsString(' -filter_complex_threads ' . FFMPEG_FILTER_THREADS, $a);
        $this->assertSame('', ffmpegThreadCaps(true), 'UHD/HDR keep every core: 4K HDR needs ~4.5 of them for real time');
        $this->assertStringNotContainsString(' -threads ', buildFfmpegInputArgs('/m/a.mkv'), 'remux copies the video, nothing to cap');
    }

    public function testInputArgsVaapiAddsHwaccelFlags(): void
    {
        $a = buildFfmpegInputArgs('/x.mkv', '', 'vaapi');
        $this->assertStringContainsString('-hwaccel vaapi', $a);
        $this->assertStringContainsString('-hwaccel_output_format vaapi', $a);
    }

    // ── buildRemuxCmd: reordering the container does not declare ────────

    /** @return array<string,mixed> what remux_parse_start_info() gives for a repaired file (Eyeshield-like, 24 i/s) */
    private function fixInfo(float $offsetPrev = -0.167): array
    {
        return ['prev' => 0.0, 'delay' => 0.167, 'offsetPrev' => $offsetPrev, 'ss' => 0.136, 'reorder' => 'fix', 'dtsShift' => 458, 'tb' => '1/1000'];
    }

    public function testRemuxReadsTheVideoInStrictModeBeforeTheFirstInputOnly(): void
    {
        $cmd = buildRemuxCmd('/m/a.mkv', 1, true, 20.141, '/tmp/x.log', '', 20.0);       // seek: two inputs
        $this->assertSame(1, substr_count($cmd, '-strict:v strict'));
        $this->assertLessThan(strpos($cmd, "-i '/m/a.mkv'"), strpos($cmd, '-strict:v strict'), 'an input option goes before the -i it applies to');
        $first = strpos($cmd, ' -i ');
        $second = strpos($cmd, ' -i ', $first + 1);
        $this->assertNotFalse($second, 'sound on its own input after a seek');
        $this->assertLessThan($first, strpos($cmd, '-strict:v strict'), 'not on the second (sound) input');
        $this->assertStringContainsString('-strict:v strict', buildRemuxCmd('/m/a.mkv', 0, true, null, '/tmp/x.log'), 'always: no effect on files that declare their depth');
        $this->assertStringNotContainsString('-strict', buildFfmpegInputArgs('/m/a.mkv'), 'the transcode and HLS paths are untouched');
    }

    public function testRemuxSecondInputHasNoInputQueueOption(): void
    {
        $cmd = buildRemuxCmd('/m/a.mkv', 0, true, 5.136, '/tmp/x.log', '', 4.92);
        $this->assertSame(2, substr_count($cmd, ' -i '), 'picture and sound inputs');
        $this->assertStringNotContainsString('-thread_queue_size', $cmd, 'ffmpeg 9 rejects it before -i');
        $this->assertSame(2, substr_count($cmd, ffmpeg_input_guard() . ' -fflags +genpts+discardcorrupt -i '), 'both inputs keep the format and protocol whitelist');
        $this->assertStringContainsString('-map 1:a:0', $cmd);
    }

    public function testRemuxShiftsTheDtsOnlyInRepairMode(): void
    {
        $fix = buildRemuxCmd('/m/a.mkv', 0, true, 5.136, '/tmp/x.log', '', 4.9, $this->fixInfo(4.9));
        $this->assertStringContainsString('-c:v copy -bsf:v setts=pts=PTS:dts=DTS+458', $fix);
        $this->assertStringNotContainsString('setts', buildRemuxCmd('/m/a.mkv', 0, true, 5.136, '/tmp/x.log', '', 4.9));
        $none = ['reorder' => 'none', 'dtsShift' => 0, 'delay' => 0.083, 'offsetPrev' => 4.9, 'prev' => 5.0, 'ss' => 5.136];
        $this->assertStringNotContainsString('setts', buildRemuxCmd('/m/a.mkv', 0, true, 5.136, '/tmp/x.log', '', 4.9, $none));
        $this->assertStringNotContainsString('-bsf:v', buildRemuxCmd('/m/a.mkv', 0, true, 5.136, '/tmp/x.log', '', 4.9, $none));
    }

    public function testStartFromZeroOfARepairedFileDelaysTheInputByTheDelay(): void
    {
        $cmd = buildRemuxCmd('/m/a.mkv', 0, true, null, '/tmp/x.log', '', null, $this->fixInfo());
        $this->assertStringContainsString("-itsoffset '0.167' -strict:v strict", $cmd);
        $this->assertSame(1, substr_count($cmd, ' -i '), 'one input');
        $this->assertStringContainsString('setts=pts=PTS:dts=DTS+458', $cmd);
    }

    public function testStartFromZeroOfAHealthyFileKeepsItsCommandToTheByte(): void
    {
        foreach ([0.083, 0.1, 0.0] as $delay) {   // up to 0.1 s: nothing moves (a 4 frames delay at 24 i/s is 0.167)
            $info = ['reorder' => 'none', 'dtsShift' => 0, 'delay' => $delay, 'offsetPrev' => -$delay, 'prev' => 0.0, 'ss' => 0.002];
            $with = buildRemuxCmd('/m/a.mkv', 0, true, null, '/tmp/x.log', '', null, $info);
            $this->assertSame(buildRemuxCmd('/m/a.mkv', 0, true, null, '/tmp/x.log'), $with, "delay $delay");
            $this->assertStringNotContainsString('-itsoffset', $with);
        }
    }

    public function testNoStartOffsetWhenTheStreamIsStartedBySeeking(): void
    {
        $cmd = buildRemuxCmd('/m/a.mkv', 0, true, 5.136, '/tmp/x.log', '', 4.9, $this->fixInfo(4.9));
        $this->assertSame(1, substr_count($cmd, '-itsoffset'), 'only the existing sound/picture alignment one');
        $this->assertStringContainsString("-itsoffset '0.236'", $cmd);
    }

    public function testNoStartOffsetWhenThePictureStartsAfterContentZero(): void
    {
        // first keyframe at 0.3 s: offsetPrev (0.3 - 0.167) is positive, nothing negative to delay away
        $info = $this->fixInfo(0.133);
        $cmd = buildRemuxCmd('/m/a.mkv', 0, true, null, '/tmp/x.log', '', null, $info);
        $this->assertStringNotContainsString('-itsoffset', $cmd);
        $this->assertStringContainsString('setts=pts=PTS:dts=DTS+458', $cmd, 'the repair itself does not depend on the head offset');
    }

    // ── buildFmp4MuxerArgs ──────────────────────────────────────────────

    public function testFmp4MuxerHasFragmentFlags(): void
    {
        $a = buildFmp4MuxerArgs();
        $this->assertStringContainsString('frag_keyframe', $a);
        $this->assertStringContainsString('empty_moov', $a);
    }
}
