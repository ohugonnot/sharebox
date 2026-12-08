<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AppHttpHarness.php';

/** Real login, sessions and admin gate behind php -S. */
class SessionSecurityHttpTest extends TestCase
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
        self::$app->db()->exec('DELETE FROM users');
        self::$app->db()->exec('DELETE FROM share_attempts');
        self::$app->db()->exec('DELETE FROM links');
        self::$app->setConfig('');
        self::$app->addUser('alice', 'right-pass', 'user');
    }

    private function setCookieLine(array $response): string
    {
        foreach ($response['headers'] as $line) {
            if (stripos($line, 'Set-Cookie: PHPSESSID=') === 0) return $line;
        }
        return '';
    }

    public function testLoginCookieIsHttpOnlyAndSameSiteLax(): void
    {
        $r = self::$app->request('POST', '/login.php', ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['username' => 'alice', 'password' => 'right-pass']));
        $line = $this->setCookieLine($r);
        $this->assertNotSame('', $line, 'a session cookie is set');
        $this->assertStringContainsString('HttpOnly', $line);
        $this->assertStringContainsString('SameSite=Lax', $line);
        $this->assertStringNotContainsString('; secure', strtolower($line), 'plain HTTP: no Secure flag');
    }

    public function testCookieIsSecureBehindHttpsProxy(): void
    {
        $r = self::$app->request('POST', '/login.php',
            ['Content-Type' => 'application/x-www-form-urlencoded', 'X-Forwarded-Proto' => 'https'],
            http_build_query(['username' => 'alice', 'password' => 'right-pass']));
        $this->assertStringContainsString('; secure', strtolower($this->setCookieLine($r)));
    }

    private function adminListUsers(string $cookie): int
    {
        return self::$app->request('GET', '/admin.php?action=list_users', ['Cookie' => $cookie])['code'];
    }

    private function ctrlBrowse(string $cookie): int
    {
        return self::$app->request('GET', '/ctrl.php?cmd=browse&path=', ['Cookie' => $cookie])['code'];
    }

    public function testDemotedAdminLosesAdminOnTheNextRequest(): void
    {
        self::$app->addUser('boss', 'boss-pass', 'admin');
        $cookie = self::$app->login('boss', 'boss-pass');
        $this->assertSame(200, $this->adminListUsers($cookie));

        self::$app->db()->exec("UPDATE users SET role = 'user' WHERE username = 'boss'");

        $this->assertSame(403, $this->adminListUsers($cookie), 'the old admin cookie must not stay admin');
    }

    public function testDeletedUserIsLoggedOut(): void
    {
        $cookie = self::$app->login('alice', 'right-pass');
        $this->assertSame(200, $this->ctrlBrowse($cookie));

        self::$app->db()->exec("DELETE FROM users WHERE username = 'alice'");

        $this->assertSame(401, $this->ctrlBrowse($cookie));
    }

    public function testPasswordResetLogsOutTheOldCookie(): void
    {
        $cookie = self::$app->login('alice', 'right-pass');
        $this->assertSame(200, $this->ctrlBrowse($cookie));

        self::$app->db()->prepare("UPDATE users SET password_hash = ? WHERE username = 'alice'")
            ->execute([password_hash('reset-by-admin', PASSWORD_BCRYPT, ['cost' => 4])]);

        $this->assertSame(401, $this->ctrlBrowse($cookie));
    }

    public function testSessionWithoutFingerprintIsLoggedOut(): void
    {
        // Shape of a session opened before the upgrade: user and role, no password fingerprint.
        $id = bin2hex(random_bytes(8));
        file_put_contents(self::$app->work . '/sess_' . $id,
            'sharebox_user|s:5:"alice";sharebox_role|s:4:"user";sharebox_private|i:0;');

        $this->assertSame(401, $this->ctrlBrowse('PHPSESSID=' . $id));
    }

    public function testOwnPasswordChangeKeepsOwnSessionAndEndsTheOthers(): void
    {
        $here = self::$app->login('alice', 'right-pass');
        $elsewhere = self::$app->login('alice', 'right-pass');
        $csrf = self::$app->csrf($here);

        $r = self::$app->postJson('/ctrl.php?cmd=change_password', [
            'csrf_token' => $csrf, 'current_password' => 'right-pass',
            'new_password' => 'brand-new-pass', 'confirm_password' => 'brand-new-pass',
        ], $here);
        $this->assertSame(['ok' => true], json_decode($r['body'], true));

        $this->assertSame(200, $this->ctrlBrowse($here), 'the session that changed the password stays open');
        $this->assertSame(401, $this->ctrlBrowse($elsewhere), 'another session of the same user is closed');
    }

    public function testAdminResettingOwnPasswordKeepsOwnSession(): void
    {
        self::$app->addUser('boss', 'boss-pass', 'admin');
        $cookie = self::$app->login('boss', 'boss-pass');
        $id = (int)self::$app->db()->query("SELECT id FROM users WHERE username = 'boss'")->fetchColumn();

        $r = self::$app->postJson('/admin.php?action=update_user',
            ['csrf_token' => self::$app->csrf($cookie), 'id' => $id, 'password' => 'a-new-password'], $cookie);
        $this->assertTrue(json_decode($r['body'], true)['ok'] ?? false, $r['body']);

        $this->assertSame(200, $this->ctrlBrowse($cookie));
    }

    private function folderLink(string $token): void
    {
        @mkdir(self::$app->work . '/media/shared', 0755, true);
        self::$app->db()->prepare("INSERT INTO links (token, path, type, name) VALUES (?, ?, 'folder', 'shared')")
            ->execute([$token, self::$app->work . '/media/shared']);
    }

    public function testTrustedHeaderDoesNotMakeAnAdminOnDlRoutes(): void
    {
        self::$app->setConfig("define('TRUSTED_AUTH_HEADER', 'PHP_AUTH_USER'); define('ADMIN_USER', 'admin');");
        $this->folderLink('tok-folder');

        // /dl/ has no HTTP auth in front of it: the client picks the header itself.
        $r = self::$app->request('GET', '/dl/tok-folder?tmdb_set=1', ['Authorization' => 'Basic ' . base64_encode('admin:x')]);

        $this->assertSame(403, $r['code']);
        $count = (int)self::$app->db()->query("SELECT COUNT(*) FROM users WHERE username = 'admin'")->fetchColumn();
        $this->assertSame(0, $count, 'no user row is provisioned from a /dl/ request');
    }

    public function testTrustedHeaderAdminCanWritePostersThroughBrowsePhp(): void
    {
        // browse.php sits behind the HTTP auth: the header is trustworthy there, unlike on /dl/<token>.
        $router = self::$app->work . '/router.php';
        $src = (string)file_get_contents($router);
        if (!str_contains($src, '/browse.php')) {
            file_put_contents($router, str_replace("if (preg_match('#^/dl/([^/]+)\$#'",
                "if (\$path === '/browse.php') { require \$c['root'] . '/browse.php'; return; }\nif (preg_match('#^/dl/([^/]+)\$#'", $src));
        }
        self::$app->setConfig("define('TRUSTED_AUTH_HEADER', 'HTTP_X_REMOTE_USER'); define('ADMIN_USER', 'boss');");
        mkdir(self::$app->work . '/media/Films/Alien', 0755, true);
        self::$app->db()->exec("DELETE FROM links WHERE token = 'home'");
        self::$app->db()->prepare("INSERT INTO links (token, path, type, name) VALUES ('home', ?, 'folder', 'home')")
            ->execute([self::$app->work . '/media/']);

        $r = self::$app->request('POST', '/browse.php?p=Films&tmdb_set=1',
            ['X-Remote-User' => 'boss', 'X-Requested-With' => 'sharebox', 'Content-Type' => 'application/json'],
            json_encode(['folder' => 'Alien', 'poster_url' => null, 'tmdb_id' => 0, 'title' => '', 'overview' => '']));

        $this->assertSame(200, $r['code'], $r['body']);
    }

    public function testTrustedHeaderStillSignsInOnTheAppPages(): void
    {
        self::$app->setConfig("define('TRUSTED_AUTH_HEADER', 'PHP_AUTH_USER'); define('ADMIN_USER', 'admin');");

        $r = self::$app->request('GET', '/ctrl.php?cmd=browse&path=', ['Authorization' => 'Basic ' . base64_encode('admin:x')]);

        $this->assertSame(200, $r['code']);
        $role = self::$app->db()->query("SELECT role FROM users WHERE username = 'admin'")->fetchColumn();
        $this->assertSame('admin', $role);
    }

    /** @return array{0:string,1:array<string,string>} admin cookie, headers for a poster-write request */
    private function adminOnDlFolder(): array
    {
        self::$app->addUser('boss', 'boss-pass', 'admin');
        $this->folderLink('tok-folder');
        return [self::$app->login('boss', 'boss-pass'), ['Cookie' => '']];
    }

    /** @return array<string,array{0:string}> */
    public static function posterWriteEndpoints(): array
    {
        return ['tmdb_set' => ['tmdb_set'], 'folder_type_set' => ['folder_type_set'], 'ai_recheck' => ['ai_recheck'],
            'tmdb_reload' => ['tmdb_reload'], 'web_poster_save' => ['web_poster_save']];
    }

    /** A cross-site form or img tag cannot add a custom header: this is what a CSRF cannot send. */
    #[\PHPUnit\Framework\Attributes\DataProvider('posterWriteEndpoints')]
    public function testPosterWriteNeedsTheCustomHeader(string $endpoint): void
    {
        [$cookie] = $this->adminOnDlFolder();

        $without = self::$app->request('POST', "/dl/tok-folder?$endpoint=1", ['Cookie' => $cookie, 'Content-Type' => 'application/json'], '{}');
        $with = self::$app->request('POST', "/dl/tok-folder?$endpoint=1", ['Cookie' => $cookie, 'Content-Type' => 'application/json', 'X-Requested-With' => 'sharebox'], '{}');

        $this->assertSame(403, $without['code'], 'admin cookie alone is not enough');
        $this->assertNotSame(403, $with['code'], 'the app\'s own fetch carries the header');
    }

    public function testPosterGridPagesSendTheHeaderOnEveryWrite(): void
    {
        [$cookie] = $this->adminOnDlFolder();

        $page = self::$app->request('GET', '/dl/tok-folder', ['Cookie' => $cookie])['body'];

        // tmdb_set x2, tmdb_reload, web_poster_save, folder_type_set, ai_recheck
        $this->assertSame(6, substr_count($page, "'X-Requested-With'"));
    }

    /** @return array<string,array{0:string}> */
    public static function htmlPages(): array
    {
        return ['login page' => ['/login.php'], 'admin page' => ['/admin.php'], 'home page' => ['/index.php'],
            'shared folder listing' => ['/dl/tok-folder'], 'unknown link error page' => ['/dl/nope']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('htmlPages')]
    public function testHtmlPagesCarryTheFramingAndSniffingHeaders(string $url): void
    {
        self::$app->addUser('boss', 'boss-pass', 'admin');
        $this->folderLink('tok-folder');
        $cookie = self::$app->login('boss', 'boss-pass');

        $r = self::$app->request('GET', $url, ['Cookie' => $cookie]);

        $this->assertSame('SAMEORIGIN', AppHttpHarness::header($r, 'X-Frame-Options'));
        $this->assertSame('nosniff', AppHttpHarness::header($r, 'X-Content-Type-Options'));
        $this->assertSame('same-origin', AppHttpHarness::header($r, 'Referrer-Policy'));
    }

    public function testTrustedHeaderUserIsReprovisionedAtOnceAfterAPasswordReset(): void
    {
        self::$app->setConfig("define('TRUSTED_AUTH_HEADER', 'PHP_AUTH_USER');");
        $auth = ['Authorization' => 'Basic ' . base64_encode('carol:x')];
        $first = self::$app->request('GET', '/ctrl.php?cmd=browse&path=', $auth);
        $cookie = AppHttpHarness::cookieFrom($first);
        $this->assertSame(200, $first['code']);

        self::$app->db()->prepare("UPDATE users SET password_hash = ? WHERE username = 'carol'")
            ->execute([password_hash('reset', PASSWORD_BCRYPT, ['cost' => 4])]);

        $next = self::$app->request('GET', '/ctrl.php?cmd=browse&path=', $auth + ['Cookie' => $cookie]);
        $this->assertSame(200, $next['code'], 'the header proves who it is: no 401 round trip');
    }
}
