<?php

use PHPUnit\Framework\TestCase;

class SemaphoreTest extends TestCase
{
    protected function tearDown(): void
    {
        // Verrous du dossier de la suite seulement (STREAM_SLOT_DIR, tests/bootstrap.php), jamais ceux de la prod
        foreach (glob(dirname(streamSlotPath(1)) . '/sharebox_stream_slot_*.lock') ?: [] as $f) {
            if (is_dir($f)) @rmdir($f); else @unlink($f);
        }
    }

    public function testSlotsLiveOutsideTheProductionTmp(): void
    {
        $this->assertNotSame('/tmp', dirname(streamSlotPath(1)));
    }

    public function testAnUnopenableSlotIsSkippedNotFatal(): void
    {
        // Slot 1 cannot be opened (here a directory; in production a file of another user in a sticky /tmp)
        $this->assertTrue(mkdir(streamSlotPath(1)));
        $log = ini_set('error_log', $tmpLog = tempnam(sys_get_temp_dir(), 'sb_slotlog_'));
        try {
            [$fp, $waited] = acquireStreamSlot();
            $this->assertIsResource($fp);
            $this->assertFalse($waited);
            $this->assertSame(realpath(streamSlotPath(2)), realpath(stream_get_meta_data($fp)['uri']));
            releaseStreamSlot($fp);
            $this->assertStringContainsString('stream slot lock unusable', (string)file_get_contents($tmpLog));
        } finally {
            ini_set('error_log', (string)$log);
            @unlink($tmpLog);
        }
    }

    public function testAcquireOneSlot(): void
    {
        [$fp, $waited] = acquireStreamSlot();
        $this->assertIsResource($fp);
        $this->assertFalse($waited);
        releaseStreamSlot($fp);
    }

    public function testAcquireAllSlots(): void
    {
        if (!defined('STREAM_MAX_CONCURRENT')) {
            define('STREAM_MAX_CONCURRENT', 3);
        }
        $max = STREAM_MAX_CONCURRENT;

        $slots = [];
        for ($i = 0; $i < $max; $i++) {
            [$fp, $waited] = acquireStreamSlot();
            $this->assertFalse($waited, "Slot $i should not wait");
            $slots[] = $fp;
        }

        // Release all
        foreach ($slots as $fp) {
            releaseStreamSlot($fp);
        }
    }

    public function testReleaseAndReacquire(): void
    {
        [$fp1, $waited1] = acquireStreamSlot();
        $this->assertFalse($waited1);
        releaseStreamSlot($fp1);

        [$fp2, $waited2] = acquireStreamSlot();
        $this->assertFalse($waited2);
        releaseStreamSlot($fp2);
    }
}
