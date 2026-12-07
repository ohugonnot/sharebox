<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../db.php';

/**
 * Tests d'EXÉCUTION réels du helper probe_cache_data() et de ses 3 consommateurs
 * (getSubtitleCount / isHDRFile / hasAudioTrack) — extraits d'une duplication du
 * même SELECT. On insère de vraies lignes en base et on appelle les fonctions :
 * c'est le comportement qui est vérifié, pas le texte source.
 */
class ProbeCacheDataTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = get_db();
        $this->db->exec('DELETE FROM probe_cache');
    }

    private function seed(string $path, array $result): void
    {
        $stmt = $this->db->prepare('INSERT INTO probe_cache (path, mtime, result) VALUES (:p, :m, :r)');
        $stmt->execute([':p' => $path, ':m' => 1, ':r' => json_encode($result)]);
    }

    public function testReturnsNullWhenAbsent(): void
    {
        $this->assertNull(probe_cache_data($this->db, '/does/not/exist.mkv'));
    }

    public function testReturnsNullOnCorruptJson(): void
    {
        $this->db->prepare('INSERT INTO probe_cache (path, mtime, result) VALUES (?, 1, ?)')
                 ->execute(['/bad.mkv', 'not-json{']);
        $this->assertNull(probe_cache_data($this->db, '/bad.mkv'));
    }

    public function testDecodesStoredResult(): void
    {
        $this->seed('/a.mkv', ['audio' => [['codec' => 'aac']], 'subtitles' => ['en', 'fr']]);
        $data = probe_cache_data($this->db, '/a.mkv');
        $this->assertIsArray($data);
        $this->assertCount(2, $data['subtitles']);
    }

    public function testGetSubtitleCount(): void
    {
        $this->seed('/s.mkv', ['subtitles' => ['en', 'fr', 'jp']]);
        $this->assertSame(3, getSubtitleCount($this->db, '/s.mkv'));
        $this->assertSame(0, getSubtitleCount($this->db, '/missing.mkv'));
        $this->seed('/nosubs.mkv', ['audio' => [['codec' => 'aac']]]);
        $this->assertSame(0, getSubtitleCount($this->db, '/nosubs.mkv'));
    }

    public function testIsHDRFile(): void
    {
        $this->seed('/hdr.mkv', ['colorTransfer' => 'smpte2084']);
        $this->seed('/hlg.mkv', ['colorTransfer' => 'arib-std-b67']);
        $this->seed('/sdr.mkv', ['colorTransfer' => 'bt709']);
        $this->assertTrue(isHDRFile($this->db, '/hdr.mkv'));
        $this->assertTrue(isHDRFile($this->db, '/hlg.mkv'));
        $this->assertFalse(isHDRFile($this->db, '/sdr.mkv'));
        $this->assertFalse(isHDRFile($this->db, '/missing.mkv'));
    }

    public function testHasAudioTrack(): void
    {
        $this->seed('/withaudio.mkv', ['audio' => [['codec' => 'aac']]]);
        $this->seed('/noaudio.mkv', ['audio' => []]);
        $this->assertTrue(hasAudioTrack($this->db, '/withaudio.mkv'));
        $this->assertFalse(hasAudioTrack($this->db, '/noaudio.mkv'));
        // Pas de données probe → on suppose qu'il y a de l'audio (comportement historique).
        $this->assertTrue(hasAudioTrack($this->db, '/missing.mkv'));
    }

    // ── probe_entry_is_stale(): which cached probes must be read again ──────────

    public function testAnH264EntryWithoutTheRemuxRevisionIsStale(): void
    {
        $e = ['videoCodec' => 'h264', 'videoDelay' => 0.0, 'startLookup' => null, 'isMP4' => false, 'isMKV' => true, 'pixFmt' => 'yuv420p', 'videoStart' => 0.0];
        $this->assertTrue(probe_entry_is_stale($e, 'optin'), 'written before the reordering repair: the delay may be 4 frames short');
        $this->assertTrue(probe_entry_is_stale($e + ['remuxRev' => 1], 'on'));
        $this->assertFalse(probe_entry_is_stale($e + ['remuxRev' => REMUX_PROBE_REV], 'on'));
        $this->assertFalse(probe_entry_is_stale($e, 'off'), 'mode off: the start lookup is not wanted');
        $this->assertFalse(probe_entry_is_stale(['videoCodec' => 'hevc'] + $e, 'on'), 'only H.264 goes through the remux');
    }

    public function testAnEntryRefusedOrWithoutKeyframeIsNotAskedAgain(): void
    {
        $base = ['videoCodec' => 'h264', 'videoDelay' => null, 'remuxRev' => REMUX_PROBE_REV];
        $this->assertTrue(probe_entry_is_stale($base, 'on'), 'delay unknown and no verdict: ask again');
        $this->assertFalse(probe_entry_is_stale($base + ['startLookup' => 'none'], 'on'));
        $this->assertFalse(probe_entry_is_stale($base + ['startLookup' => 'refused'], 'on'));
    }

    // ── remux_zero_start(): what a stream from the beginning learns from the probe cache ──

    public function testZeroStartReadsTheCachedOffsetAndShiftNotJustTheDelay(): void
    {
        $f = sys_get_temp_dir() . '/sb_zero_' . bin2hex(random_bytes(4)) . '.mkv';
        file_put_contents($f, 'x');
        try {
            $this->db->prepare('INSERT INTO probe_cache (path, mtime, result) VALUES (:p, :m, :r)')->execute([':p' => $f, ':m' => (int)filemtime($f), ':r' => json_encode([
                'videoCodec' => 'h264', 'videoDelay' => 0.167, 'videoOffset0' => 0.133, 'reorder' => 'fix', 'dtsShift' => 458, 'remuxRev' => REMUX_PROBE_REV, 'startLookup' => null])]);
            $z = remux_zero_start($this->db, $f);
            $this->assertSame('ok', $z['verdict']);
            $this->assertSame(0.133, $z['info']['offsetPrev'], 'the offset of the first keyframe, not -delay');
            $this->assertSame(0.167, $z['info']['delay']);
            $this->assertSame('fix', $z['info']['reorder']);
            $this->assertSame(458, $z['info']['dtsShift']);
            // a refused file and a non-H.264 one
            $this->db->prepare('UPDATE probe_cache SET result = :r WHERE path = :p')->execute([':p' => $f, ':r' => json_encode(['videoCodec' => 'h264', 'videoDelay' => null, 'startLookup' => 'refused', 'remuxRev' => REMUX_PROBE_REV])]);
            $this->assertSame('refused', remux_zero_start($this->db, $f)['verdict']);
            $this->db->prepare('UPDATE probe_cache SET result = :r WHERE path = :p')->execute([':p' => $f, ':r' => json_encode(['videoCodec' => 'hevc', 'videoDelay' => null, 'remuxRev' => REMUX_PROBE_REV])]);
            $this->assertSame('none', remux_zero_start($this->db, $f)['verdict']);
        } finally { @unlink($f); }
    }
}
