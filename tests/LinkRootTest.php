<?php

use PHPUnit\Framework\TestCase;

class LinkRootTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/sb_lr_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/lib/alice/dir', 0755, true);
        mkdir($this->root . '/lib/bob', 0755, true);
        mkdir($this->root . '/elsewhere');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testPlainFolderUnderTheLibraryIsIntact(): void
    {
        $this->assertTrue(link_root_is_intact($this->root . '/lib/alice/dir', $this->root . '/lib/'));
    }

    public function testLibraryRootItselfMayBeASymlink(): void
    {
        symlink($this->root . '/lib', $this->root . '/libLink');

        $this->assertTrue(link_root_is_intact($this->root . '/libLink/alice/dir', $this->root . '/libLink/'));
    }

    public function testPathStoredAsARealpathStaysIntactWhenTheLibraryRootIsASymlink(): void
    {
        symlink($this->root . '/lib', $this->root . '/libLink');
        $stored = realpath($this->root . '/libLink/alice/dir');

        $this->assertTrue(link_root_is_intact($stored, $this->root . '/libLink/'));
    }

    public function testRealpathStoredRootLaterReplacedByASymlinkIsNotIntact(): void
    {
        symlink($this->root . '/lib', $this->root . '/libLink');
        $stored = realpath($this->root . '/libLink/alice/dir');
        rmdir($stored);
        symlink($this->root . '/elsewhere', $stored);

        $this->assertFalse(link_root_is_intact($stored, $this->root . '/libLink/'));
    }

    public function testRootSwappedForASymlinkToAnotherUsersFolderIsNotIntact(): void
    {
        rmdir($this->root . '/lib/alice/dir');
        symlink($this->root . '/lib/bob', $this->root . '/lib/alice/dir');

        $this->assertFalse(link_root_is_intact($this->root . '/lib/alice/dir', $this->root . '/lib/'));
    }

    public function testOwnersFolderThatIsASymlinkToAnotherDiskKeepsItsLinks(): void
    {
        mkdir($this->root . '/disk2/carol/films', 0755, true);
        symlink($this->root . '/disk2/carol', $this->root . '/lib/carol');
        $stored = realpath($this->root . '/lib/carol/films');

        $this->assertTrue(link_root_is_intact($stored, $this->root . '/lib/', 'carol'));
        $this->assertFalse(link_root_is_intact($stored, $this->root . '/lib/', 'bob'));
        $this->assertFalse(link_root_is_intact($stored, $this->root . '/lib/', null));
        $this->assertFalse(link_root_is_intact($stored, $this->root . '/lib/', ''));
    }

    public function testRootSwappedUnderTheOwnersRealFolderIsNotIntact(): void
    {
        mkdir($this->root . '/disk2/carol/films', 0755, true);
        symlink($this->root . '/disk2/carol', $this->root . '/lib/carol');
        $stored = realpath($this->root . '/lib/carol/films');
        rmdir($stored);
        symlink($this->root . '/elsewhere', $stored);

        $this->assertFalse(link_root_is_intact($stored, $this->root . '/lib/', 'carol'));
    }

    public function testCreatorNameCannotWidenTheOwnerFolderPastTheLibrary(): void
    {
        // Names from a trusted auth header are not checked against the admin username rule.
        mkdir($this->root . '/outside/x', 0755, true);
        $stored = realpath($this->root . '/outside/x');

        $this->assertFalse(link_root_is_intact($stored, $this->root . '/lib/', '..'));
        $this->assertFalse(link_root_is_intact($stored, $this->root . '/lib/', '../outside'));
    }

    public function testPathOutsideTheLibraryIsNotIntact(): void
    {
        $this->assertFalse(link_root_is_intact($this->root . '/elsewhere', $this->root . '/lib/'));
    }

    public function testMissingPathIsNotIntact(): void
    {
        $this->assertFalse(link_root_is_intact($this->root . '/lib/gone', $this->root . '/lib/'));
    }
}
