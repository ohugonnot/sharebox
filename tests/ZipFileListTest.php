<?php

use PHPUnit\Framework\TestCase;

class ZipFileListTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sb_zfl_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/album', 0755, true);
        for ($i = 0; $i < 20; $i++) {
            mkdir($this->root . "/album/d$i");
            file_put_contents($this->root . "/album/d$i/f.txt", str_repeat('x', 10));
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testWalkStopsOnceTheEntryCapIsPassed(): void
    {
        [$files] = zip_file_list($this->root . '/album', $this->root, 5, PHP_INT_MAX);

        $this->assertGreaterThan(5, count($files), 'the caller must be able to see the cap was passed');
        $this->assertLessThanOrEqual(7, count($files), 'the traversal must not go on to the 40 entries');
    }

    public function testWalkStopsOnceTheSizeCapIsPassed(): void
    {
        [$files, $total] = zip_file_list($this->root . '/album', $this->root, PHP_INT_MAX, 25);

        $this->assertGreaterThan(25, $total);
        $this->assertLessThanOrEqual(35, $total, 'the traversal must not go on to the 200 bytes');
    }

    public function testUnderTheCapsEverythingIsListed(): void
    {
        [$files, $total] = zip_file_list($this->root . '/album', $this->root, 40, 200);

        $this->assertCount(40, $files);
        $this->assertSame(200, $total);
    }
}
