<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AppHttpHarness.php';

/** Real ctrl.php, admin.php and api/* behind php -S: what a logged-in non-admin can and cannot reach. */
class AccessControlHttpTest extends TestCase
{
    private static ?AppHttpHarness $app = null;

    private static string $oldPath = '';
    private static string $stubDir = '';

    public static function setUpBeforeClass(): void
    {
        // A fake sudo first on the server's PATH: it records its arguments and stdin, and exits with the code in ./exit.
        self::$stubDir = sys_get_temp_dir() . '/sb_sudo_' . bin2hex(random_bytes(6));
        mkdir(self::$stubDir, 0755, true);
        file_put_contents(self::$stubDir . '/sudo', <<<'SH'
        #!/bin/sh
        d="$(dirname "$0")"
        printf '%s\n' "$@" >> "$d/argv"
        cat >> "$d/stdin"
        exit "$(cat "$d/exit" 2>/dev/null || echo 0)"
        SH);
        chmod(self::$stubDir . '/sudo', 0755);
        self::$oldPath = (string)getenv('PATH');
        putenv('PATH=' . self::$stubDir . ':' . self::$oldPath);
        self::$app = AppHttpHarness::start();
        putenv('PATH=' . self::$oldPath);
        if (self::$app === null) self::markTestSkipped('php -S did not start');
    }

    public static function tearDownAfterClass(): void
    {
        self::$app?->stop();
        ComicFixtures::rmrf(self::$stubDir);
    }

    protected function setUp(): void
    {
        $db = self::$app->db();
        $db->exec('DELETE FROM users');
        $db->exec('DELETE FROM links');
        $db->exec('DELETE FROM share_attempts');
        $db->exec('DELETE FROM activity_logs');
        self::$app->setConfig('');
        $media = self::$app->work . '/media';
        ComicFixtures::rmrf($media);
        foreach (['alice/own', 'bob/secret', 'open'] as $dir) mkdir("$media/$dir", 0755, true);
        self::$app->addUser('alice', 'alice-pass', 'user', 1);
        self::$app->addUser('bob', 'bob-pass', 'user', 0);
        self::$app->addUser('boss', 'boss-pass', 'admin');
    }

    /** @return array{0:string,1:string} cookie, csrf token */
    private function session(string $user): array
    {
        $cookie = self::$app->login($user, $user === 'boss' ? 'boss-pass' : "$user-pass");
        return [$cookie, self::$app->csrf($cookie)];
    }

    /** @return array{code:int, body:string} */
    private function create(string $user, string $path): array
    {
        [$cookie, $csrf] = $this->session($user);
        return self::$app->postJson('/ctrl.php?cmd=create', ['csrf_token' => $csrf, 'path' => $path], $cookie);
    }

    public function testPrivateUserCannotShareAnotherUsersFolderOnCreate(): void
    {
        $r = $this->create('alice', 'bob');

        $this->assertSame(403, $r['code'], $r['body']);
        $this->assertSame(0, (int)self::$app->db()->query("SELECT COUNT(*) FROM links")->fetchColumn());
    }

    public function testPrivateUserCreateIsRelativeToTheirOwnFolder(): void
    {
        $r = $this->create('alice', 'own');

        $this->assertSame(200, $r['code'], $r['body']);
        $path = self::$app->db()->query("SELECT path FROM links")->fetchColumn();
        $this->assertSame(realpath(self::$app->work . '/media/alice/own'), $path);
    }

    public function testPrivateUserCreateWithEmptyPathSharesOnlyTheirOwnFolder(): void
    {
        $r = $this->create('alice', '');

        $this->assertSame(200, $r['code'], $r['body']);
        $path = self::$app->db()->query("SELECT path FROM links")->fetchColumn();
        $this->assertSame(realpath(self::$app->work . '/media/alice'), $path);
    }

    public function testNonPrivateUserStillSharesFromTheMediaRoot(): void
    {
        $r = $this->create('bob', 'open');

        $this->assertSame(200, $r['code'], $r['body']);
    }

    public function testNonAdminCannotShareTheWholeMediaRoot(): void
    {
        foreach (['', '.', './'] as $path) {
            $r = $this->create('bob', $path);
            $this->assertSame(403, $r['code'], "path '$path': " . $r['body']);
        }
        $this->assertSame(0, (int)self::$app->db()->query("SELECT COUNT(*) FROM links")->fetchColumn());
    }

    public function testAdminMayShareTheWholeMediaRoot(): void
    {
        $r = $this->create('boss', '');

        $this->assertSame(200, $r['code'], $r['body']);
    }

    /** rtorrent session folders hold .torrent files with private-tracker passkeys. */
    public function testSessionFoldersAndHiddenEntriesAreNeverServed(): void
    {
        $media = self::$app->work . '/media';
        mkdir("$media/bob/secret/.session", 0755, true);
        file_put_contents("$media/bob/secret/.session/x.torrent", 'd8:announce0:e');
        file_put_contents("$media/bob/.rtorrent.rc", 'x');
        mkdir("$media/hidden-app/sub", 0755, true);
        self::$app->setConfig("define('HIDDEN_DIRS', ['hidden-app']);");

        [$cookie] = $this->session('bob');
        foreach (['bob/secret/.session', 'bob/.rtorrent.rc', 'hidden-app/sub'] as $path) {
            $browse = self::$app->request('GET', '/ctrl.php?cmd=browse&path=' . rawurlencode($path), ['Cookie' => $cookie]);
            $this->assertSame(403, $browse['code'], "browse $path: " . $browse['body']);
            $this->assertSame(403, $this->create('bob', $path)['code'], "create $path");
        }

        $search = self::$app->request('GET', '/ctrl.php?cmd=search&q=sub', ['Cookie' => $cookie]);
        $this->assertSame(200, $search['code'], $search['body']);
        $this->assertSame([], json_decode($search['body'], true)['results']);
        $this->assertSame(0, (int)self::$app->db()->query("SELECT COUNT(*) FROM links")->fetchColumn());
    }

    /** Builds bob's seedbox-like tree: torrents in several places, dotfiles, a deep dot folder that must stay served. */
    private function seedboxTree(): string
    {
        $media = self::$app->work . '/media';
        foreach (['bob/secret/.session', 'bob/downloads/watch', 'bob/storage/.rtorrent.session', 'bob/storage/.SESSION', 'bob/rel/.hack-SIGN',
                  'bob/rel/.hidden-dir/needledir', 'bob/media/deep-hidden', 'bob/.ssh', '.cache'] as $d) {
            mkdir("$media/$d", 0755, true);
        }
        file_put_contents("$media/bob/secret/.session/x.torrent", 'd8:announce0:e');
        file_put_contents("$media/bob/downloads/watch/w.torrent", 'd8:announce0:e');
        file_put_contents("$media/bob/downloads/loose.TORRENT", 'd8:announce0:e');
        file_put_contents("$media/bob/storage/.rtorrent.session/s.libtorrent_resume", 'x');
        file_put_contents("$media/bob/storage/.rtorrent.rc", 'x');
        file_put_contents("$media/bob/.rtorrent.rc", 'x');
        file_put_contents("$media/bob/secret/ok.txt", 'ok');
        file_put_contents("$media/bob/rel/.hack-SIGN/ep1.txt", 'ep1');
        file_put_contents("$media/bob/media/deep-hidden/h.txt", 'h');
        file_put_contents("$media/bob/media/h2.txt", 'h2');                               // visible twin of h.txt
        file_put_contents("$media/bob/downloads/watch/w2.torrent.added", 'd8:announce0:e');  // Transmission rename
        file_put_contents("$media/bob/downloads/x.fastresume", 'x');                     // qBittorrent
        file_put_contents("$media/bob/downloads/x.libtorrent_resume", 'x');
        file_put_contents("$media/bob/downloads/y.rtorrent", 'x');
        file_put_contents("$media/bob/storage/.SESSION/z", 'x');
        file_put_contents("$media/bob/.ssh/id_rsa", 'key');
        file_put_contents("$media/bob/.bash_history", 'x');
        file_put_contents("$media/bob/rel/.hidden-dir/needle.txt", 'n');
        file_put_contents("$media/.cache/c.txt", 'c');                                  // dot entry directly in BASE_PATH
        symlink("$media/bob/media/deep-hidden", "$media/bob/lnk");                     // harmless name, hidden target
        self::$app->setConfig("define('HIDDEN_DIRS', ['deep-hidden']);");
        return $media;
    }

    /** A public link on bob's folder, created by the admin (who may share anything). */
    private function bobLink(): string
    {
        $this->assertSame(200, $this->create('boss', 'bob')['code']);
        return (string)self::$app->db()->query("SELECT token FROM links WHERE path LIKE '%/bob'")->fetchColumn();
    }

    public function testTorrentFilesAreRefusedWhereverTheySit(): void
    {
        $this->seedboxTree();
        [$cookie] = $this->session('bob');
        foreach (['bob/downloads/watch/w.torrent', 'bob/downloads/loose.TORRENT', 'bob/storage/.rtorrent.session',
                  'bob/storage/.rtorrent.rc', 'bob/media/deep-hidden', 'bob/media/deep-hidden/h.txt',
                  'bob/downloads/watch/w2.torrent.added', 'bob/downloads/x.fastresume', 'bob/downloads/x.libtorrent_resume',
                  'bob/downloads/y.rtorrent', 'bob/storage/.SESSION', 'bob/.ssh/id_rsa', 'bob/.bash_history', 'bob/lnk',
                  '.cache', '.cache/c.txt'] as $path) {
            $browse = self::$app->request('GET', '/ctrl.php?cmd=browse&path=' . rawurlencode($path), ['Cookie' => $cookie]);
            $this->assertSame(403, $browse['code'], "browse $path");
            $this->assertSame(403, $this->create('bob', $path)['code'], "create $path");
        }
        $listing = self::$app->request('GET', '/ctrl.php?cmd=browse&path=' . rawurlencode('bob/downloads'), ['Cookie' => $cookie]);
        $names = array_column(json_decode($listing['body'], true)['entries'] ?? [], 'name');
        $this->assertSame(['watch'], $names, 'the browse listing hides .torrent files');
    }

    public function testDeepDotFolderStaysServedAndSearchable(): void
    {
        $this->seedboxTree();
        [$cookie] = $this->session('bob');
        $browse = self::$app->request('GET', '/ctrl.php?cmd=browse&path=' . rawurlencode('bob/rel/.hack-SIGN'), ['Cookie' => $cookie]);
        $this->assertSame(200, $browse['code'], $browse['body']);
        $this->assertSame(200, $this->create('bob', 'bob/rel/.hack-SIGN')['code']);

        // A link that sits on a dot folder: the search below its root must still find files.
        $token = (string)self::$app->db()->query("SELECT token FROM links WHERE path LIKE '%/.hack-SIGN'")->fetchColumn();
        $search = self::$app->request('GET', "/dl/$token?q=ep1");
        $this->assertSame(200, $search['code']);
        $this->assertStringContainsString('ep1.txt', $search['body']);
    }

    public function testPublicLinkRefusesSensitivePathsButServesTheRest(): void
    {
        $this->seedboxTree();
        $token = $this->bobLink();
        foreach (['secret/.session/x.torrent', '.rtorrent.rc', 'downloads/watch/w.torrent', 'media/deep-hidden/h.txt',
                  '.ssh/id_rsa', 'downloads/watch/w2.torrent.added', 'downloads/x.fastresume', 'lnk/h.txt'] as $p) {
            $this->assertSame(403, self::$app->request('GET', "/dl/$token?p=" . rawurlencode($p))['code'], "?p=$p");
        }
        $ok = self::$app->request('GET', "/dl/$token?p=" . rawurlencode('rel/.hack-SIGN/ep1.txt'));
        $this->assertSame(200, $ok['code']);
        $this->assertSame('ep1', $ok['body']);

        // The public listing hides what it would refuse.
        $listing = self::$app->request('GET', "/dl/$token?p=downloads");
        $this->assertSame(200, $listing['code']);
        $this->assertStringContainsString('p=' . rawurlencode('downloads/watch'), $listing['body'], 'the watch folder is listed');
        foreach (['loose.TORRENT', 'x.fastresume', 'x.libtorrent_resume', 'y.rtorrent'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $listing['body'], "listing shows $hidden");
        }
    }

    public function testPublicZipLeavesSensitiveEntriesOut(): void
    {
        $this->seedboxTree();
        $token = $this->bobLink();
        $r = self::$app->request('GET', "/dl/$token?zip=1");
        $this->assertSame(200, $r['code']);
        $zipFile = tempnam(sys_get_temp_dir(), 'acl-zip');
        file_put_contents($zipFile, $r['body']);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipFile) === true, 'a readable ZIP');
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) $names[] = $zip->getNameIndex($i);
        $zip->close();
        unlink($zipFile);
        $flat = implode("\n", $names);
        $this->assertStringContainsString('secret/ok.txt', $flat);
        $this->assertStringContainsString('.hack-SIGN/ep1.txt', $flat);
        foreach (['.torrent', 'TORRENT', '.rtorrent', 'deep-hidden', '.session', '.SESSION', '.ssh', '.bash_history', 'fastresume', 'libtorrent', 'lnk/'] as $leak) {
            $this->assertStringNotContainsString($leak, $flat, "ZIP must not carry $leak");
        }
    }

    /**
     * Crowds bob's tree with entries the searches must leave out (torrent files in watch folders, files
     * in HIDDEN_DIRS folders), named like the one real result. Crowded folders are created both before
     * and after the real one, so that with the tmpfs order the harness uses (/dev/shm: newest first) or
     * creation order, find(1) walks a crowded folder before the real result. Hash-ordered file systems
     * (ext4) may not: SensitiveFindTest checks the find clauses themselves, whatever the order.
     */
    private function crowdedTree(string $media, int $n): void
    {
        $fill = function (string $dir, string $ext) use ($media, $n): void {
            mkdir("$media/bob/$dir", 0755, true);
            for ($k = 1; $k <= $n; $k++) file_put_contents(sprintf('%s/bob/%s/Show.S01E%03d.%s', $media, $dir, $k, $ext), 'x');
        };
        $fill('a-watch', 'torrent');
        $fill('media/deep-hidden/a', 'mkv');
        mkdir("$media/bob/real", 0755, true);
        file_put_contents("$media/bob/real/Show.S01E001.mkv", 'v');
        $fill('z-watch', 'torrent');
        $fill('z-hidden', 'mkv');
        self::$app->setConfig("define('HIDDEN_DIRS', ['deep-hidden', 'z-hidden']);");
    }

    public function testPublicSearchHidesTorrentsAndHiddenDirs(): void
    {
        $media = $this->seedboxTree();
        $token = $this->bobLink();
        $torrents = self::$app->request('GET', "/dl/$token?q=torrent");
        $this->assertSame(200, $torrents['code']);
        $this->assertStringNotContainsString('w.torrent', $torrents['body']);
        $this->assertStringNotContainsString('loose.TORRENT', $torrents['body']);
        $this->assertStringNotContainsString('w2.torrent.added', $torrents['body']);
        $hidden = self::$app->request('GET', "/dl/$token?q=h");
        $this->assertSame(200, $hidden['code']);
        $this->assertStringContainsString('h2.txt', $hidden['body'], 'a visible match is still found');
        $this->assertStringNotContainsString('deep-hidden', $hidden['body']);
        // The page echoes the query in its title: check the result entries, not the word.
        $this->assertStringNotContainsString('.hidden-dir', self::$app->request('GET', "/dl/$token?q=needle")['body'], 'dot folders below the root are pruned (files and folders)');
        $this->assertStringNotContainsString('p=lnk', self::$app->request('GET', "/dl/$token?q=lnk")['body'], 'a link to a hidden folder is refused');

        $this->crowdedTree($media, 60);    // more than the 50 file results the page keeps, per crowded folder
        $crowded = self::$app->request('GET', "/dl/$token?q=Show");
        $this->assertStringContainsString('p=' . rawurlencode('real/Show.S01E001.mkv'), $crowded['body'], 'torrents and hidden folders must not push real results off the page');
    }

    public function testAccountSearchHidesTorrentsHiddenDirsAndLinks(): void
    {
        $media = $this->seedboxTree();
        [$cookie] = $this->session('bob');
        $search = function (string $q) use ($cookie): array {
            $r = self::$app->request('GET', '/ctrl.php?cmd=search&q=' . rawurlencode($q), ['Cookie' => $cookie]);
            $this->assertSame(200, $r['code'], $r['body']);
            return array_column(json_decode($r['body'], true)['results'], 'path');
        };
        $this->assertSame([], array_values(array_filter($search('torrent'), fn($p) => stripos($p, 'torrent') !== false)));
        $h = $search('h');
        $this->assertContains('bob/media/h2.txt', $h);
        $this->assertSame([], array_values(array_filter($h, fn($p) => str_contains($p, 'deep-hidden'))));
        $this->assertSame([], $search('needle'), 'dot folders below the root are pruned');
        $this->assertSame([], $search('lnk'), 'a link to a hidden folder is refused');

        $this->crowdedTree($media, 160);   // more than the 150 results the account search keeps, per crowded folder
        $this->assertSame(['bob/real/Show.S01E001.mkv'], $search('Show'), 'torrents and hidden folders must not push real results off');
    }

    public function testMarkWatchedRefusesASensitiveFile(): void
    {
        $media = $this->seedboxTree();
        [$cookie, $csrf] = $this->session('bob');
        $refused = self::$app->postJson('/ctrl.php?cmd=mark_watched', ['csrf_token' => $csrf, 'path' => "$media/bob/downloads/watch/w.torrent"], $cookie);
        $this->assertSame(404, $refused['code'], $refused['body']);
        $allowed = self::$app->postJson('/ctrl.php?cmd=mark_watched', ['csrf_token' => $csrf, 'path' => "$media/bob/secret/ok.txt"], $cookie);
        $this->assertSame(200, $allowed['code'], $allowed['body']);
    }

    /** @return array<string,array{0:string}> */
    public static function dotDotPaths(): array
    {
        // NVME_PATH is accepted by is_path_within(): a '..' hop out of the media root lands there.
        return ['up and into nvme' => ['../nvme/x'], 'in the middle' => ['open/../../nvme/x']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dotDotPaths')]
    public function testDotDotSegmentsAreRefusedByBrowseAndCreate(string $path): void
    {
        is_dir(self::$app->work . '/nvme/x') || mkdir(self::$app->work . '/nvme/x', 0755, true);
        self::$app->setConfig("define('NVME_PATH', " . var_export(self::$app->work . '/nvme', true) . ');');

        [$cookie, $csrf] = $this->session('boss');
        $browse = self::$app->request('GET', '/ctrl.php?cmd=browse&path=' . rawurlencode($path), ['Cookie' => $cookie]);
        $create = self::$app->postJson('/ctrl.php?cmd=create', ['csrf_token' => $csrf, 'path' => $path], $cookie);

        $this->assertSame(403, $browse['code'], $browse['body']);
        $this->assertSame(403, $create['code'], $create['body']);
    }

    public function testNulByteInAPathIsRefusedNotAServerError(): void
    {
        [$cookie, $csrf] = $this->session('boss');
        $path = "open\0/x";
        $browse = self::$app->request('GET', '/ctrl.php?cmd=browse&path=' . rawurlencode($path), ['Cookie' => $cookie]);
        $create = self::$app->postJson('/ctrl.php?cmd=create', ['csrf_token' => $csrf, 'path' => $path], $cookie);
        $watched = self::$app->postJson('/ctrl.php?cmd=mark_watched', ['csrf_token' => $csrf, 'path' => $path], $cookie);

        $this->assertSame(403, $browse['code'], $browse['body']);
        $this->assertSame(403, $create['code'], $create['body']);
        $this->assertSame(404, $watched['code'], $watched['body']);
    }

    public function testMarkWatchedAnswersTheSameForAnExistingAndAMissingPathOutsideThePrivateFolder(): void
    {
        $media = self::$app->work . '/media';
        file_put_contents("$media/bob/secret/film.txt", 'x');
        [$cookie, $csrf] = $this->session('alice');

        $existing = self::$app->postJson('/ctrl.php?cmd=mark_watched', ['csrf_token' => $csrf, 'path' => "$media/bob/secret/film.txt"], $cookie);
        $missing = self::$app->postJson('/ctrl.php?cmd=mark_watched', ['csrf_token' => $csrf, 'path' => "$media/bob/secret/nope.txt"], $cookie);

        $this->assertSame(404, $missing['code'], $missing['body']);
        $this->assertSame(404, $existing['code'], $existing['body']);
    }

    public function testLinkRootSwappedAfterAServedRequestIsRefusedDespiteTheRealpathCache(): void
    {
        $w = self::$app->work;
        mkdir("$w/outside");
        file_put_contents("$w/outside/secret.txt", 'NOT YOURS');
        mkdir("$w/media/open/dir");
        file_put_contents("$w/media/open/dir/mine.txt", 'MINE');
        self::$app->db()->prepare("INSERT INTO links (token, path, type, name) VALUES ('swap-tok', ?, 'folder', 'x')")->execute(["$w/media/open/dir"]);
        // php -S is one process here: this request fills the realpath cache the swap must not hide behind.
        $this->assertSame(200, self::$app->request('GET', '/dl/swap-tok?p=mine.txt')['code']);

        ComicFixtures::rmrf("$w/media/open/dir");
        symlink("$w/outside", "$w/media/open/dir");
        $after = self::$app->request('GET', '/dl/swap-tok?p=secret.txt');

        $this->assertSame(403, $after['code']);
        $this->assertStringNotContainsString('NOT YOURS', $after['body']);
    }

    public function testPrivateUserFolderSwappedAfterABrowseIsRefusedDespiteTheRealpathCache(): void
    {
        $media = self::$app->work . '/media';
        file_put_contents("$media/alice/own/mine.txt", 'MINE');
        file_put_contents("$media/bob/secret/bobs-plan.txt", 'NOT YOURS');
        [$cookie, $csrf] = $this->session('alice');
        // php -S is one process here: this browse fills the realpath cache the swap must not hide behind.
        $this->assertSame(200, self::$app->request('GET', '/ctrl.php?cmd=browse&path=own', ['Cookie' => $cookie])['code']);

        ComicFixtures::rmrf("$media/alice/own");
        symlink("$media/bob/secret", "$media/alice/own");
        $browse = self::$app->request('GET', '/ctrl.php?cmd=browse&path=own', ['Cookie' => $cookie]);
        $create = self::$app->postJson('/ctrl.php?cmd=create', ['csrf_token' => $csrf, 'path' => 'own/bobs-plan.txt'], $cookie);

        $this->assertSame(403, $browse['code'], $browse['body']);
        $this->assertStringNotContainsString('bobs-plan', $browse['body']);
        $this->assertSame(403, $create['code'], $create['body']);
    }

    public function testPrivateUserFolderSwappedAfterAMarkWatchedIsRefusedDespiteTheRealpathCache(): void
    {
        $media = self::$app->work . '/media';
        file_put_contents("$media/alice/own/mine.txt", 'MINE');
        file_put_contents("$media/bob/secret/bobs-plan.txt", 'NOT YOURS');
        [$cookie, $csrf] = $this->session('alice');
        $first = self::$app->postJson('/ctrl.php?cmd=mark_watched', ['csrf_token' => $csrf, 'path' => "$media/alice/own/mine.txt"], $cookie);
        $this->assertSame(200, $first['code'], $first['body']);

        ComicFixtures::rmrf("$media/alice/own");
        symlink("$media/bob/secret", "$media/alice/own");
        $after = self::$app->postJson('/ctrl.php?cmd=mark_watched', ['csrf_token' => $csrf, 'path' => "$media/alice/own/bobs-plan.txt"], $cookie);

        $this->assertSame(404, $after['code'], $after['body']);
    }

    public function testNamesContainingDotsAreNotMistakenForDotDot(): void
    {
        mkdir(self::$app->work . '/media/open/a..b', 0755, true);
        [$cookie] = $this->session('boss');

        $r = self::$app->request('GET', '/ctrl.php?cmd=browse&path=' . rawurlencode('open/a..b'), ['Cookie' => $cookie]);

        $this->assertSame(200, $r['code'], $r['body']);
    }

    private function linkId(?string $createdBy): int
    {
        $db = self::$app->db();
        $db->prepare("INSERT INTO links (token, path, type, name, created_by) VALUES (?, ?, 'folder', 'x', ?)")
            ->execute(['tok-' . bin2hex(random_bytes(3)), self::$app->work . '/media/open', $createdBy]);
        return (int)$db->lastInsertId();
    }

    private function sendEmail(string $user, int $linkId): int
    {
        [$cookie, $csrf] = $this->session($user);
        return self::$app->postJson('/ctrl.php?cmd=send_email',
            ['csrf_token' => $csrf, 'id' => $linkId, 'email' => 'friend@example.com'], $cookie)['code'];
    }

    public function testSendEmailIsRefusedOnSomeoneElsesLink(): void
    {
        $this->assertSame(403, $this->sendEmail('bob', $this->linkId('alice')));
    }

    public function testSendEmailIsRefusedOnAnOwnerlessLinkForNonAdmins(): void
    {
        $this->assertSame(403, $this->sendEmail('bob', $this->linkId(null)));
    }

    public function testSendEmailPassesTheOwnershipCheckForTheOwnerAndTheAdmin(): void
    {
        // The harness swallows mail() and reports it sent, so the owner and the admin get a plain 200.
        $this->assertSame(200, $this->sendEmail('bob', $this->linkId('bob')));
        $this->assertSame(200, $this->sendEmail('boss', $this->linkId('alice')));
    }

    /** @return array<string,array{0:string}> */
    public static function dashboardApis(): array
    {
        return ['sysinfo' => ['/api/sysinfo.php'], 'speed' => ['/api/speed.php'], 'quota' => ['/api/quota.php'],
            'netspeed_history' => ['/api/netspeed_history.php'], 'active_torrents' => ['/api/active_torrents.php'],
            'torrent_stats' => ['/api/torrent_stats.php?action=list&range=7d']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dashboardApis')]
    public function testDashboardApisAreAdminOnly(string $url): void
    {
        [$userCookie] = $this->session('bob');
        [$adminCookie] = $this->session('boss');

        $asUser = self::$app->request('GET', $url, ['Cookie' => $userCookie]);
        $asAdmin = self::$app->request('GET', $url, ['Cookie' => $adminCookie]);

        $this->assertSame(403, $asUser['code'], $asUser['body']);
        $this->assertNotSame(403, $asAdmin['code']);
        $this->assertNotSame(401, $asAdmin['code']);
    }

    public function testAdminActionsThatChangeStateRefuseGet(): void
    {
        [$cookie] = $this->session('boss');
        $bobId = (int)self::$app->db()->query("SELECT id FROM users WHERE username = 'bob'")->fetchColumn();
        self::$app->db()->exec("INSERT INTO links (token, path, type, name, expires_at) VALUES ('old', '/x', 'file', 'x', '2000-01-01 00:00:00')");

        // Every action of the switch except the read-only ones: a cross-site <img> or link sends a GET.
        preg_match_all("/^            case '([a-z_]+)':/m", file_get_contents(__DIR__ . '/../admin.php'), $m);
        $readOnly = ['list_users', 'tmdb_status', 'tmdb_scan_log', 'ai_scan_status', 'ai_scan_log'];
        $writing = array_diff($m[1], $readOnly);
        $this->assertGreaterThanOrEqual(8, count($writing));
        $this->assertContains('purge_expired', $writing);
        foreach ($writing as $action) {
            $extra = $action === 'delete_user' ? "&id=$bobId" : ($action === 'restart_rtorrent' ? '&username=bob' : '');
            $r = self::$app->request('GET', "/admin.php?action=$action$extra", ['Cookie' => $cookie]);
            $this->assertSame(405, $r['code'], "GET $action");
        }

        $this->assertSame(1, (int)self::$app->db()->query("SELECT COUNT(*) FROM links WHERE token = 'old'")->fetchColumn());
        $this->assertSame(1, (int)self::$app->db()->query("SELECT COUNT(*) FROM users WHERE id = $bobId")->fetchColumn());
    }

    public function testAdminReadOnlyActionsStillAnswerGet(): void
    {
        [$cookie] = $this->session('boss');

        foreach (['list_users', 'tmdb_status', 'tmdb_scan_log', 'ai_scan_status', 'ai_scan_log'] as $action) {
            $r = self::$app->request('GET', "/admin.php?action=$action", ['Cookie' => $cookie]);
            $this->assertSame(200, $r['code'], "GET $action");
        }
    }

    public function testAdminStateChangingActionStillWorksByPost(): void
    {
        [$cookie, $csrf] = $this->session('boss');

        $r = self::$app->postJson('/admin.php?action=purge_expired', ['csrf_token' => $csrf], $cookie);

        $this->assertSame(200, $r['code']);
        $this->assertTrue(json_decode($r['body'], true)['ok']);
    }

    public function testAdminCannotSetAPasswordUnderEightCharacters(): void
    {
        [$cookie, $csrf] = $this->session('boss');
        $bobId = (int)self::$app->db()->query("SELECT id FROM users WHERE username = 'bob'")->fetchColumn();
        $oldHash = self::$app->db()->query("SELECT password_hash FROM users WHERE id = $bobId")->fetchColumn();

        $create = self::$app->postJson('/admin.php?action=create_user', ['csrf_token' => $csrf, 'username' => 'dave', 'password' => '1234567'], $cookie);
        $update = self::$app->postJson('/admin.php?action=update_user', ['csrf_token' => $csrf, 'id' => $bobId, 'password' => '1234567'], $cookie);

        $this->assertStringContainsString('8 caractères', json_decode($create['body'], true)['error'] ?? '');
        $this->assertStringContainsString('8 caractères', json_decode($update['body'], true)['error'] ?? '');
        $this->assertSame(0, (int)self::$app->db()->query("SELECT COUNT(*) FROM users WHERE username = 'dave'")->fetchColumn());
        $this->assertSame($oldHash, self::$app->db()->query("SELECT password_hash FROM users WHERE id = $bobId")->fetchColumn());
    }

    public function testAdminCanSetAnEightCharacterPassword(): void
    {
        [$cookie, $csrf] = $this->session('boss');

        $create = self::$app->postJson('/admin.php?action=create_user', ['csrf_token' => $csrf, 'username' => 'dave', 'password' => '12345678'], $cookie);

        $this->assertTrue(json_decode($create['body'], true)['ok'] ?? false, $create['body']);
    }

    /** @return array<string,array{0:string}> */
    public static function dlDotDotQueries(): array
    {
        return ['plain' => ['../../nvme/x'], 'double encoded' => ['%252e%252e/%252e%252e/nvme/x']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dlDotDotQueries')]
    public function testShareLinkRefusesDotDotIntoNvme(string $p): void
    {
        is_dir(self::$app->work . '/nvme/x') || mkdir(self::$app->work . '/nvme/x', 0755, true);
        self::$app->setConfig("define('NVME_PATH', " . var_export(self::$app->work . '/nvme', true) . ');');
        file_put_contents(self::$app->work . '/nvme/x/secret.txt', 'secret');
        is_dir(self::$app->work . '/media/shared') || mkdir(self::$app->work . '/media/shared', 0755, true);
        self::$app->db()->prepare("INSERT INTO links (token, path, type, name) VALUES ('tok-folder', ?, 'folder', 'shared')")
            ->execute([self::$app->work . '/media/shared']);

        $r = self::$app->request('GET', '/dl/tok-folder?p=' . $p);

        $this->assertSame(403, $r['code']);
        $this->assertStringNotContainsString('secret.txt', $r['body']);
    }

    public function testShareLinkStillOpensAFolderWhoseNameHoldsTwoDots(): void
    {
        mkdir(self::$app->work . '/media/shared/a..b', 0755, true);
        self::$app->db()->prepare("INSERT INTO links (token, path, type, name) VALUES ('tok-folder', ?, 'folder', 'shared')")
            ->execute([self::$app->work . '/media/shared']);

        $this->assertSame(200, self::$app->request('GET', '/dl/tok-folder?p=a..b')['code']);
    }

    public function testUserNameCannotStartWithADash(): void
    {
        [$cookie, $csrf] = $this->session('boss');

        $r = self::$app->postJson('/admin.php?action=create_user', ['csrf_token' => $csrf, 'username' => '-rf', 'password' => '12345678'], $cookie);

        $this->assertStringContainsString('Username', json_decode($r['body'], true)['error'] ?? '');
        $this->assertSame(0, (int)self::$app->db()->query("SELECT COUNT(*) FROM users WHERE username = '-rf'")->fetchColumn());
    }

    /** @return array{0:string,1:string,2:int} admin cookie, csrf, bob's id, with seedbox mode on and a fresh stub log */
    private function seedboxAdmin(int $stubExit): array
    {
        self::$app->setConfig('define(\'SEEDBOX_MODE\', true);');
        foreach (['argv', 'stdin'] as $f) @unlink(self::$stubDir . '/' . $f);
        file_put_contents(self::$stubDir . '/exit', (string)$stubExit);
        [$cookie, $csrf] = $this->session('boss');
        $bobId = (int)self::$app->db()->query("SELECT id FROM users WHERE username = 'bob'")->fetchColumn();
        return [$cookie, $csrf, $bobId];
    }

    public function testSeedboxPasswordGoesToTheWrapperOnStdinNotArgv(): void
    {
        [$cookie, $csrf, $bobId] = $this->seedboxAdmin(0);

        $r = self::$app->postJson('/admin.php?action=update_user', ['csrf_token' => $csrf, 'id' => $bobId, 'password' => 'new-bob-pass'], $cookie);

        $this->assertTrue(json_decode($r['body'], true)['ok'] ?? false, $r['body']);
        $argv = file_get_contents(self::$stubDir . '/argv');
        $this->assertSame("/usr/local/bin/sharebox-setpass\nbob\n", $argv);
        $this->assertSame('new-bob-pass', file_get_contents(self::$stubDir . '/stdin'));
        $hash = self::$app->db()->query("SELECT password_hash FROM users WHERE id = $bobId")->fetchColumn();
        $this->assertTrue(password_verify('new-bob-pass', $hash));
    }

    public function testChangingAPasswordRetiresTheSavedFirstRunPassword(): void
    {
        $file = self::$app->work . '/initial-admin-password';
        file_put_contents($file, "bob-pass\n");
        [$bobCookie, $bobCsrf] = $this->session('bob');
        [$bossCookie, $bossCsrf] = $this->session('boss');
        $bobId = (int)self::$app->db()->query("SELECT id FROM users WHERE username = 'bob'")->fetchColumn();

        $own = self::$app->postJson('/ctrl.php?cmd=change_password', ['csrf_token' => $bobCsrf, 'current_password' => 'bob-pass', 'new_password' => 'bob-pass-2', 'confirm_password' => 'bob-pass-2'], $bobCookie);

        $this->assertTrue(json_decode($own['body'], true)['ok'] ?? false, $own['body']);
        $this->assertFileDoesNotExist($file, 'own password change');

        file_put_contents($file, "boss-pass\n");
        self::$app->postJson('/admin.php?action=update_user', ['csrf_token' => $bossCsrf, 'id' => $bobId, 'password' => 'bob-pass-3'], $bossCookie);
        $this->assertFileExists($file, 'boss-pass still opens the boss account');

        file_put_contents($file, "bob-pass-3\n");
        self::$app->postJson('/admin.php?action=update_user', ['csrf_token' => $bossCsrf, 'id' => $bobId, 'password' => 'bob-pass-4'], $bossCookie);
        $this->assertFileDoesNotExist($file, 'admin sets a new password');
    }

    public function testSeedboxStopGoesThroughTheRtorrentWrapper(): void
    {
        [$cookie, $csrf] = $this->seedboxAdmin(0);

        self::$app->postJson('/admin.php?action=stop_rtorrent', ['csrf_token' => $csrf, 'username' => 'bob'], $cookie);

        $this->assertSame("/usr/local/bin/sharebox-rtorrent\nstop\nbob\n", file_get_contents(self::$stubDir . '/argv'));
    }

    public function testSeedboxRestartGoesThroughTheRtorrentWrapperThenAsksTheStatus(): void
    {
        [$cookie, $csrf] = $this->seedboxAdmin(0);

        self::$app->postJson('/admin.php?action=restart_rtorrent', ['csrf_token' => $csrf, 'username' => 'bob'], $cookie);

        $this->assertSame(
            "/usr/local/bin/sharebox-rtorrent\nrestart\nbob\n/usr/local/bin/sharebox-rtorrent\nis-active\nbob\n",
            file_get_contents(self::$stubDir . '/argv')
        );
    }

    public function testSeedboxUserListAsksTheStatusOfEveryUserThroughTheWrapper(): void
    {
        [$cookie] = $this->seedboxAdmin(0);

        self::$app->request('GET', '/admin.php?action=list_users', ['Cookie' => $cookie]);

        $argv = file_get_contents(self::$stubDir . '/argv');
        $this->assertSame(3, substr_count($argv, "/usr/local/bin/sharebox-rtorrent\nis-active\n"));
        $this->assertStringContainsString("is-active\nbob\n", $argv);
        $this->assertStringNotContainsString('systemctl', $argv);
    }

    public function testDeletingAUserDeletesTheirShareLinksOnly(): void
    {
        [$cookie, $csrf] = $this->session('boss');
        $bobId = (int)self::$app->db()->query("SELECT id FROM users WHERE username = 'bob'")->fetchColumn();
        $insert = self::$app->db()->prepare("INSERT INTO links (token, path, type, name, created_by) VALUES (?, '/x', 'folder', 'x', ?)");
        foreach ([['tok-bob', 'bob'], ['tok-alice', 'alice'], ['tok-none', null]] as $row) $insert->execute($row);

        $r = self::$app->postJson('/admin.php?action=delete_user', ['csrf_token' => $csrf, 'id' => $bobId], $cookie);

        $this->assertTrue(json_decode($r['body'], true)['ok'] ?? false, $r['body']);
        $tokens = self::$app->db()->query("SELECT token FROM links ORDER BY token")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['tok-alice', 'tok-none'], $tokens);
    }

    public function testSeedboxWrapperFailureIsShownAndNothingIsChanged(): void
    {
        [$cookie, $csrf, $bobId] = $this->seedboxAdmin(3);
        $oldHash = self::$app->db()->query("SELECT password_hash FROM users WHERE id = $bobId")->fetchColumn();

        $r = self::$app->postJson('/admin.php?action=update_user', ['csrf_token' => $csrf, 'id' => $bobId, 'password' => 'new-bob-pass'], $cookie);

        $this->assertStringContainsString('Mot de passe seedbox non mis à jour', json_decode($r['body'], true)['error'] ?? '');
        $this->assertSame($oldHash, self::$app->db()->query("SELECT password_hash FROM users WHERE id = $bobId")->fetchColumn());
        $this->assertSame(0, (int)self::$app->db()->query("SELECT COUNT(*) FROM activity_logs WHERE event_type = 'admin_edit_user'")->fetchColumn());
    }

    public function testWrapperExit70MeansNotASeedboxLoginAndShareBoxIsUpdatedAlone(): void
    {
        // 70: the user is not in the htpasswd file (the first admin, a header-provisioned user).
        [$cookie, $csrf, $bobId] = $this->seedboxAdmin(70);

        $r = self::$app->postJson('/admin.php?action=update_user', ['csrf_token' => $csrf, 'id' => $bobId, 'password' => 'new-bob-pass'], $cookie);

        $this->assertTrue(json_decode($r['body'], true)['ok'] ?? false, $r['body']);
        $this->assertSame("/usr/local/bin/sharebox-setpass\nbob\n", file_get_contents(self::$stubDir . '/argv'), 'the wrapper decides, for every seedbox-shaped name');
        $hash = self::$app->db()->query("SELECT password_hash FROM users WHERE id = $bobId")->fetchColumn();
        $this->assertTrue(password_verify('new-bob-pass', $hash));
        $this->assertSame(1, (int)self::$app->db()->query("SELECT COUNT(*) FROM activity_logs WHERE event_type = 'admin_edit_user'")->fetchColumn());
    }

    public function testWrapperExit2IsAFailureNotAnUnknownUser(): void
    {
        // A child killed by SIGINT reads as 2 in proc_close(): it must not pass for "not a seedbox login".
        [$cookie, $csrf, $bobId] = $this->seedboxAdmin(2);
        $oldHash = self::$app->db()->query("SELECT password_hash FROM users WHERE id = $bobId")->fetchColumn();

        $r = self::$app->postJson('/admin.php?action=update_user', ['csrf_token' => $csrf, 'id' => $bobId, 'password' => 'new-bob-pass'], $cookie);

        $this->assertStringContainsString('Mot de passe seedbox non mis à jour', json_decode($r['body'], true)['error'] ?? '');
        $this->assertSame($oldHash, self::$app->db()->query("SELECT password_hash FROM users WHERE id = $bobId")->fetchColumn());
    }

    public function testNamesThatCannotBeSeedboxLoginsNeverReachTheWrapper(): void
    {
        [$cookie, $csrf] = $this->seedboxAdmin(3);
        self::$app->addUser('John', 'john-pass', 'user'); // not creatable in the panel, but a trusted header or the config can make it
        $id = (int)self::$app->db()->query("SELECT id FROM users WHERE username = 'John'")->fetchColumn();

        $r = self::$app->postJson('/admin.php?action=update_user', ['csrf_token' => $csrf, 'id' => $id, 'password' => 'new-bob-pass'], $cookie);

        $this->assertTrue(json_decode($r['body'], true)['ok'] ?? false, $r['body']);
        $this->assertFileDoesNotExist(self::$stubDir . '/argv');
        $hash = self::$app->db()->query("SELECT password_hash FROM users WHERE id = $id")->fetchColumn();
        $this->assertTrue(password_verify('new-bob-pass', $hash));
    }

    public function testFailedUpdateDoesNotPromoteTheUser(): void
    {
        [$cookie, $csrf, $bobId] = $this->seedboxAdmin(3);
        $role = fn(int $id) => self::$app->db()->query("SELECT role FROM users WHERE id = $id")->fetchColumn();

        $wrapperFails = self::$app->postJson('/admin.php?action=update_user', ['csrf_token' => $csrf, 'id' => $bobId, 'role' => 'admin', 'password' => 'new-bob-pass'], $cookie);
        $tooShort = self::$app->postJson('/admin.php?action=update_user', ['csrf_token' => $csrf, 'id' => $bobId, 'role' => 'admin', 'password' => 'short'], $cookie);

        $this->assertArrayHasKey('error', json_decode($wrapperFails['body'], true));
        $this->assertArrayHasKey('error', json_decode($tooShort['body'], true));
        $this->assertSame('user', $role($bobId));
    }

    public function testSeedboxModeShowsTheSameWayInTheHeaderAndTheAdminPage(): void
    {
        [$cookie] = $this->seedboxAdmin(0);

        $page = self::$app->request('GET', '/index.php', ['Cookie' => $cookie])['body'];
        $users = json_decode(self::$app->request('GET', '/admin.php?action=list_users', ['Cookie' => $cookie])['body'], true);

        $this->assertTrue($users['seedbox_mode']);
        $this->assertStringContainsString(':8443', $page);
    }
}
