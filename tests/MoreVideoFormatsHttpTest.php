<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Containers a browser cannot open (MPEG-TS, MPEG-PS, ASF, FLV, DivX-in-AVI, OGM, 3GP), through the real download.php
 * (tools/remux-recette/router.php on a throwaway port): the probe answers, the page offers the player, and the stream the
 * player asks for starts and is valid MP4. One real ffmpeg sample per format. Needs ffmpeg/ffprobe, skipped without; never as root.
 */
#[Group('ffmpeg')]
class MoreVideoFormatsHttpTest extends TestCase
{
    private static string $work = '';
    private static string $syn = '';
    private static $proc = null;
    private static int $port = 0;

    /** file => [ffmpeg output options, video codec the probe must report, stream mode of the player] */
    private const SAMPLES = [
        'ts.ts'     => ['-c:v libx264 -preset veryfast -bf 0 -g 25 -c:a aac -f mpegts', 'h264', 'remux'],
        'bd.m2ts'   => ['-c:v libx264 -preset veryfast -bf 0 -g 25 -c:a ac3 -f mpegts -mpegts_m2ts_mode 1', 'h264', 'remux'],
        'cam.mts'   => ['-c:v libx264 -preset veryfast -bf 0 -g 25 -c:a ac3 -f mpegts -mpegts_m2ts_mode 1', 'h264', 'remux'],
        'film.mpg'  => ['-c:v mpeg2video -b:v 800k -g 12 -c:a mp2 -f mpeg', 'mpeg2video', 'transcode'],
        'film.mpeg' => ['-c:v mpeg2video -b:v 800k -g 12 -c:a mp2 -f mpeg', 'mpeg2video', 'transcode'],
        'disc.vob'  => ['-c:v mpeg2video -b:v 800k -g 12 -c:a mp2 -f vob', 'mpeg2video', 'transcode'],
        'clip.wmv'  => ['-c:v wmv2 -b:v 500k -c:a wmav2 -f asf', 'wmv2', 'transcode'],
        'clip.flv'  => ['-c:v flv -b:v 500k -c:a libmp3lame -ar 44100 -f flv', 'flv1', 'transcode'],
        'clip.divx' => ['-c:v mpeg4 -vtag DIVX -b:v 500k -c:a libmp3lame -f avi', 'mpeg4', 'transcode'],
        'clip.ogm'  => ['-c:v libtheora -b:v 500k -c:a libvorbis -f ogg', 'theora', 'transcode'],
    ];

    private static function sh(string $cmd): string
    {
        return (string)shell_exec($cmd . ' 2>/dev/null');
    }

    public static function setUpBeforeClass(): void
    {
        if (posix_geteuid() === 0) self::markTestSkipped('Never run as root');
        if (!preg_match('/libx264/', self::sh('ffmpeg -hide_banner -encoders')) || self::sh('ffprobe -version') === '') {
            self::markTestSkipped('ffmpeg with libx264 and ffprobe are needed');
        }
        $probe = @stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) self::markTestSkipped('Cannot allocate a local port');
        self::$port = (int)explode(':', stream_socket_get_name($probe, false))[1];
        fclose($probe);
        self::$work = sys_get_temp_dir() . '/sb_formats_' . bin2hex(random_bytes(5));
        self::$syn = self::$work . '/syn';
        mkdir(self::$syn, 0755, true);
        foreach (self::SAMPLES as $name => [$opts]) {
            self::sh('ffmpeg -nostdin -v error -y -f lavfi -i testsrc2=s=160x90:r=25:d=10 -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=10" -shortest '
                . $opts . ' ' . escapeshellarg(self::$syn . '/' . $name));
        }
        $env = ['PATH' => getenv('PATH'), 'SBR_ROOT' => realpath(__DIR__ . '/..'), 'SBR_WORK' => self::$work . '/work', 'SBR_SYN' => self::$syn, 'SBR_REMUX_MODE' => 'on', 'HOME' => self::$work];
        mkdir(self::$work . '/work', 0755, true);
        $cmd = sprintf('exec %s -d display_errors=0 -S 127.0.0.1:%d %s', escapeshellarg(PHP_BINARY), self::$port, escapeshellarg(realpath(__DIR__ . '/../tools/remux-recette/router.php')));
        self::$proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, null, $env);
        for ($i = 0; $i < 50; $i++) {
            $fp = @fsockopen('127.0.0.1', self::$port, $e1, $e2, 0.2);
            if ($fp) { fclose($fp); return; }
            usleep(100000);
        }
        self::cleanUp();
        self::markTestSkipped('php -S did not start');
    }

    public static function tearDownAfterClass(): void
    {
        self::cleanUp();
    }

    private static function cleanUp(): void
    {
        if (is_resource(self::$proc)) {
            $st = proc_get_status(self::$proc);
            if ($st['running']) {
                @posix_kill($st['pid'], SIGTERM);
                for ($i = 0; $i < 20 && proc_get_status(self::$proc)['running']; $i++) usleep(50000);
                if (proc_get_status(self::$proc)['running']) @posix_kill($st['pid'], SIGKILL);
            }
            proc_close(self::$proc);
        }
        if (self::$work !== '' && str_starts_with(self::$work, sys_get_temp_dir() . '/sb_formats_')) {
            shell_exec('rm -rf -- ' . escapeshellarg(self::$work));
        }
    }

    /** @return array{int, string} status, body */
    private function get(string $qs, float $timeout = 40.0): array
    {
        $fp = stream_socket_client('tcp://127.0.0.1:' . self::$port, $en, $es, 5);
        $this->assertNotFalse($fp);
        fwrite($fp, "GET /dl/syn?$qs HTTP/1.0\r\nHost: localhost\r\n\r\n");
        stream_set_timeout($fp, (int)ceil($timeout));
        $raw = '';
        $deadline = microtime(true) + $timeout;
        while (!feof($fp) && microtime(true) < $deadline) {
            $chunk = fread($fp, 65536);
            if ($chunk === false || ($chunk === '' && stream_get_meta_data($fp)['timed_out'])) break;
            $raw .= $chunk;
        }
        fclose($fp);
        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        preg_match('#^HTTP/\S+ (\d+)#', $head, $m);
        return [(int)($m[1] ?? 0), $body];
    }

    /** @return array<string, array{string, string, string}> */
    public static function samples(): array
    {
        $out = [];
        foreach (self::SAMPLES as $name => [, $codec, $mode]) $out[$name] = [$name, $codec, $mode];
        return $out;
    }

    /** @dataProvider samples */
    public function testThePlayerPageIsOffered(string $name): void
    {
        [$code, $body] = $this->get('p=' . rawurlencode($name) . '&play=1');
        $this->assertSame(200, $code);
        $this->assertStringContainsString('<video', $body);
    }

    /** @dataProvider samples */
    public function testTheProbeReadsTheFileAndRefusesNativeForTheMode(string $name, string $codec, string $mode): void
    {
        [$code, $body] = $this->get('p=' . rawurlencode($name) . '&probe=1');
        $this->assertSame(200, $code);
        $j = json_decode($body, true);
        $this->assertIsArray($j, substr($body, 0, 120));
        $this->assertSame($codec, $j['videoCodec']);
        $this->assertEqualsWithDelta(10.0, (float)$j['duration'], 0.6);
        $this->assertNotEmpty($j['audio']);
        $this->assertFalse($j['isMP4'] || $j['isMKV'], 'not a container the browser opens: the player never picks native');
    }

    /** @dataProvider samples */
    public function testTheStreamTheModeNeedsStartsAndIsValid(string $name, string $codec, string $mode): void
    {
        $qs = 'p=' . rawurlencode($name) . '&stream=' . $mode . '&audio=0' . ($mode === 'transcode' ? '&quality=480' : '');
        [$code, $body] = $this->get($qs);
        $this->assertSame(200, $code, substr($body, 0, 160));
        $f = self::$work . '/out-' . md5($name) . '.mp4';
        file_put_contents($f, $body);
        $j = json_decode(self::sh('ffprobe -v error -show_entries stream=codec_type,codec_name:format=duration -of json ' . escapeshellarg($f)), true);
        $this->assertIsArray($j, 'ffprobe reads the stream');
        $types = array_column($j['streams'], 'codec_type');
        $this->assertContains('video', $types);
        $this->assertContains('audio', $types);
        $this->assertEqualsWithDelta(10.0, (float)$j['format']['duration'], 1.0);
        if ($mode === 'remux') $this->assertContains('h264', array_column($j['streams'], 'codec_name'), 'video copied');
    }

    /** @dataProvider samples */
    public function testSeekStartsPastTheMiddle(string $name, string $codec, string $mode): void
    {
        $p = 'p=' . rawurlencode($name);
        $start = '5';
        if ($mode === 'remux') {
            [$kc, $kb] = $this->get($p . '&keyframe=5&mode=remux');
            $k = json_decode($kb, true);
            $this->assertTrue($k['ok'] ?? false, $kb);
            $start = sprintf('%.3f', $k['prev']);
        }
        [$code, $body] = $this->get($p . '&stream=' . $mode . '&audio=0&start=' . $start . ($mode === 'transcode' ? '&quality=480' : ''));
        $this->assertSame(200, $code, substr($body, 0, 160));
        $f = self::$work . '/seek-' . md5($name) . '.mp4';
        file_put_contents($f, $body);
        $d = (float)(json_decode(self::sh('ffprobe -v error -show_entries format=duration -of json ' . escapeshellarg($f)), true)['format']['duration'] ?? 0);
        $this->assertEqualsWithDelta(10.0 - (float)$start, $d, 1.5, 'the stream holds what is left after the seek point');
    }

    public function testTheGuardStillRefusesAManifestNamedAsATsFile(): void
    {
        file_put_contents(self::$syn . '/fake.ts', "#EXTM3U\n#EXT-X-VERSION:3\n#EXTINF:1,\nfile:///etc/hostname\n#EXT-X-ENDLIST\n");
        [$code, $body] = $this->get('p=fake.ts&probe=1');
        $j = json_decode($body, true);
        $this->assertTrue($code !== 200 || empty($j['videoCodec']), 'an HLS playlist is not probed: ' . substr($body, 0, 120));
    }
}
