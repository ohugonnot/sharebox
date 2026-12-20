<?php

use PHPUnit\Framework\TestCase;

class FormatAndMimeTest extends TestCase
{
    /**
     * @dataProvider formatTailleProvider
     */
    public function testFormatTaille(int $bytes, string $expected): void
    {
        $this->assertSame($expected, format_taille($bytes));
    }

    public static function formatTailleProvider(): array
    {
        return [
            'zero' => [0, '0 o'],
            'octets' => [1023, '1023 o'],
            'kilo exact' => [1024, '1 Ko'],
            'mega exact' => [1048576, '1 Mo'],
            'giga exact' => [1073741824, '1 Go'],
            '1.5 Go' => [1610612736, '1.5 Go'],
        ];
    }

    /**
     * @dataProvider streamMimeProvider
     */
    public function testGetStreamMime(string $ext, ?string $expected): void
    {
        $this->assertSame($expected, get_stream_mime($ext));
    }

    public static function streamMimeProvider(): array
    {
        return [
            'mp4' => ['mp4', 'video/mp4'],
            'mkv' => ['mkv', 'video/x-matroska'],
            'mp3' => ['mp3', 'audio/mpeg'],
            'flac' => ['flac', 'audio/flac'],
            'm4b' => ['m4b', 'audio/mp4'],
            'txt' => ['txt', null],
            'jpg' => ['jpg', null],
            'ts' => ['ts', 'video/mp2t'],
            'm2ts' => ['m2ts', 'video/mp2t'],
            'mts' => ['mts', 'video/mp2t'],
            'mpg' => ['mpg', 'video/mpeg'],
            'mpeg' => ['mpeg', 'video/mpeg'],
            'vob' => ['vob', 'video/mpeg'],
            'wmv' => ['wmv', 'video/x-ms-wmv'],
            'flv' => ['flv', 'video/x-flv'],
            'divx' => ['divx', 'video/x-msvideo'],
            'ogm' => ['ogm', 'video/ogg'],
            '3gp' => ['3gp', 'video/3gpp'],
        ];
    }

    /**
     * The guard names the demuxers ffmpeg may pick for each accepted extension: a new extension without its
     * demuxer would be probed and refused, one with too many would open manifests.
     *
     * @dataProvider demuxerProvider
     */
    public function testInputGuardAllowsTheDemuxerOfEachNewExtension(string $demuxer): void
    {
        $this->assertMatchesRegularExpression('/-format_whitelist [a-z0-9,]*\b' . $demuxer . '\b/', ffmpeg_input_guard());
    }

    public static function demuxerProvider(): array
    {
        return ['mpegts' => ['mpegts'], 'mpeg ps' => ['mpeg'], 'asf' => ['asf'], 'flv' => ['flv'], 'avi' => ['avi'], 'ogg' => ['ogg'], '3gp' => ['3gp']];
    }

    public function testInputGuardStillRefusesManifestsAndPlaylists(): void
    {
        $guard = ffmpeg_input_guard();
        foreach (['dash', 'hls', 'applehttp', 'concat', 'ffconcat', 'image2', 'rtsp', 'sdp', 'tee'] as $d) {
            $this->assertDoesNotMatchRegularExpression('/-format_whitelist [a-z0-9,]*\b' . $d . '\b/', $guard, $d);
        }
    }

    /**
     * @dataProvider mediaTypeProvider
     */
    public function testGetMediaType(string $filename, ?string $expected): void
    {
        $this->assertSame($expected, get_media_type($filename));
    }

    public static function mediaTypeProvider(): array
    {
        return [
            'video mkv' => ['movie.mkv', 'video'],
            'audio mp3' => ['song.mp3', 'audio'],
            'video ts upper' => ['Show.S01E01.TS', 'video'],
            'video wmv' => ['clip.wmv', 'video'],
            'video vob' => ['VTS_01_1.VOB', 'video'],
            'pdf null' => ['doc.pdf', null],
        ];
    }
}
