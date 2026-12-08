<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AppHttpHarness.php';

/** index.php link cards: a folder link stays usable after its ZIP limit, so its card must not look dead. */
class LinkCardHttpTest extends TestCase
{
    private static ?AppHttpHarness $app = null;

    public static function setUpBeforeClass(): void
    {
        self::$app = AppHttpHarness::start();
        if (self::$app === null) self::markTestSkipped('php -S did not start');
    }

    public static function tearDownAfterClass(): void
    {
        self::$app?->stop();
    }

    protected function setUp(): void
    {
        $db = self::$app->db();
        $db->exec('DELETE FROM users');
        $db->exec('DELETE FROM links');
        self::$app->addUser('boss', 'boss-pass', 'admin');
        $ins = $db->prepare('INSERT INTO links (token, path, type, name, max_downloads, download_count) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute(['dir-tok', '/media/album', 'folder', 'album', 1, 1]);
        $ins->execute(['file-tok', '/media/a.mkv', 'file', 'a.mkv', 1, 1]);
    }

    public function testFolderLinkPastItsZipLimitIsNotShownAsExpired(): void
    {
        $page = self::$app->request('GET', '/index.php', ['Cookie' => self::$app->login('boss', 'boss-pass')])['body'];

        $this->assertMatchesRegularExpression('#<div class="link-card">(?:(?!<div class="link-card[ "]).)*dir-tok#s', $page);
    }

    public function testFileLinkPastItsLimitIsStillShownAsExpired(): void
    {
        $page = self::$app->request('GET', '/index.php', ['Cookie' => self::$app->login('boss', 'boss-pass')])['body'];

        $this->assertMatchesRegularExpression('#<div class="link-card is-expired">(?:(?!<div class="link-card[ "]).)*file-tok#s', $page);
    }
}
