<?php

use PHPUnit\Framework\TestCase;

/**
 * The find(1) clauses the searches build: whatever order the file system lists entries in,
 * torrent names and dot entries never come out, and a real match does.
 */
class SensitiveFindTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sb_sfind_' . bin2hex(random_bytes(6));
        foreach (['watch', 'real', '.session', 'rel/.hidden'] as $d) mkdir("$this->root/$d", 0755, true);
        foreach (['watch/Show.S01E001.torrent', 'watch/Show.S01E002.torrent.added', 'watch/Show.fastresume',
                  'watch/Show.libtorrent_resume', 'watch/Show.rtorrent', '.session/Show.torrent', 'rel/.hidden/Show.mkv',
                  'real/Show.S01E001.mkv'] as $f) {
            file_put_contents("$this->root/$f", 'x');
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testSearchClausesKeepOnlyTheRealMatch(): void
    {
        $cmd = 'find ' . escapeshellarg($this->root) . ' -mindepth 1 -maxdepth 8 ' . sensitive_find_prune()
             . " -iname '*Show*' " . SENSITIVE_FIND_EXCLUDES . ' -print';
        exec($cmd, $out);
        sort($out);
        $this->assertSame(["$this->root/real/Show.S01E001.mkv"], $out);
    }
}
