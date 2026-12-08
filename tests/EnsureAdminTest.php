<?php

use PHPUnit\Framework\TestCase;

class EnsureAdminTest extends TestCase
{
    private static \PDO $db;
    private array $savedUsers = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../db.php';
        require_once __DIR__ . '/../functions.php';
        require_once __DIR__ . '/../auth.php';
        self::$db = get_db();
    }

    protected function setUp(): void
    {
        $this->savedUsers = self::$db->query('SELECT * FROM users')->fetchAll();
        self::$db->exec('DELETE FROM users');
        putenv('SHAREBOX_ADMIN_PASS');
        putenv('SHAREBOX_ADMIN_USER');
        $this->clearPasswordFile();
    }

    private function clearPasswordFile(): void
    {
        is_dir($this->passwordFile()) ? rmdir($this->passwordFile()) : @unlink($this->passwordFile());
    }

    protected function tearDown(): void
    {
        putenv('SHAREBOX_ADMIN_PASS');
        putenv('SHAREBOX_ADMIN_USER');
        $this->clearPasswordFile();
        self::$db->exec('DELETE FROM users');
        $ins = self::$db->prepare('INSERT INTO users (id, username, password_hash, role, created_at) VALUES (?, ?, ?, ?, ?)');
        foreach ($this->savedUsers as $u) {
            $ins->execute([$u['id'], $u['username'], $u['password_hash'], $u['role'], $u['created_at']]);
        }
    }

    private function passwordFile(): string
    {
        return dirname(DB_PATH) . '/initial-admin-password';
    }

    public function testGeneratedPasswordGoesToAPrivateFileNotToTheErrorLog(): void
    {
        $errorLog = tempnam(sys_get_temp_dir(), 'sb_errlog_');
        $previous = ini_set('error_log', $errorLog);

        $pass = ensure_admin_exists();

        ini_set('error_log', (string)$previous);
        $logged = (string)file_get_contents($errorLog);
        unlink($errorLog);
        $this->assertFileExists($this->passwordFile());
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->passwordFile())), -4));
        $saved = rtrim((string)file_get_contents($this->passwordFile()), "\r\n");
        $this->assertSame($pass, $saved);
        $hash = self::$db->query("SELECT password_hash FROM users WHERE username = 'admin'")->fetchColumn();
        $this->assertTrue(password_verify($saved, $hash));
        $this->assertStringNotContainsString($pass, $logged);
        $this->assertStringContainsString($this->passwordFile(), $logged);
    }

    public function testSavedPasswordIsRemovedOnceItOpensNoAccount(): void
    {
        @ensure_admin_exists();
        retire_initial_admin_password();
        $this->assertFileExists($this->passwordFile(), 'still the password of the admin');

        self::$db->prepare("UPDATE users SET password_hash = ? WHERE username = 'admin'")->execute([password_hash('changed-pass-1', PASSWORD_BCRYPT)]);
        retire_initial_admin_password();

        $this->assertFileDoesNotExist($this->passwordFile());
    }

    public function testSavedPasswordStaysWhileAnyAccountStillAcceptsIt(): void
    {
        $ins = self::$db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, ?, 'user')");
        $ins->execute(['first', password_hash('other-pass-1', PASSWORD_BCRYPT)]);
        $ins->execute(['second', password_hash('saved-pass-1', PASSWORD_BCRYPT)]);
        file_put_contents($this->passwordFile(), "saved-pass-1\n");

        retire_initial_admin_password();
        $this->assertFileExists($this->passwordFile(), 'the matching account is not the first one');

        $ins->execute(['third', password_hash('x-pass-123', PASSWORD_BCRYPT)]);
        self::$db->exec("UPDATE users SET password_hash = '" . password_hash('moved-on-1', PASSWORD_BCRYPT) . "' WHERE username = 'second'");
        retire_initial_admin_password();
        $this->assertFileDoesNotExist($this->passwordFile());
    }

    public function testAnEmptySavedPasswordFileIsKept(): void
    {
        self::$db->prepare("INSERT INTO users (username, password_hash, role) VALUES ('a', ?, 'user')")->execute([password_hash('some-pass-1', PASSWORD_BCRYPT)]);
        file_put_contents($this->passwordFile(), '');

        retire_initial_admin_password();

        $this->assertFileExists($this->passwordFile());
    }

    public function testTheLoginPageHitDoesNotTouchTheSavedPasswordFile(): void
    {
        self::$db->prepare("INSERT INTO users (username, password_hash, role) VALUES ('a', ?, 'user')")->execute([password_hash('some-pass-1', PASSWORD_BCRYPT)]);
        file_put_contents($this->passwordFile(), "nobody-has-it\n");

        ensure_admin_exists();

        $this->assertFileExists($this->passwordFile(), 'no bcrypt work on every anonymous request');
    }

    public function testUnwritablePasswordFileFallsBackToTheErrorLog(): void
    {
        mkdir($this->passwordFile());
        $errorLog = tempnam(sys_get_temp_dir(), 'sb_errlog_');
        $previous = ini_set('error_log', $errorLog);
        $tempGlob = dirname($this->passwordFile()) . '/.sb_tmp_*';
        $tempsBefore = glob($tempGlob);

        $pass = @ensure_admin_exists();

        ini_set('error_log', (string)$previous);
        $logged = (string)file_get_contents($errorLog);
        unlink($errorLog);
        $this->assertStringContainsString($pass, $logged, 'the admin must not be locked out');
        $this->assertSame($tempsBefore, glob($tempGlob), 'no temp file left with the password');
    }

    public function testEmptyDbWithoutPasswordGeneratesOne(): void
    {
        $pass = @ensure_admin_exists();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $pass);
        $rows = self::$db->query('SELECT username, password_hash, role FROM users')->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertSame('admin', $rows[0]['username']);
        $this->assertSame('admin', $rows[0]['role']);
        $this->assertTrue(password_verify($pass, $rows[0]['password_hash']));
    }

    public function testEmptyDbWithProvidedPasswordReturnsNull(): void
    {
        putenv('SHAREBOX_ADMIN_USER=boss');
        putenv('SHAREBOX_ADMIN_PASS=given-pass-1');

        $this->assertNull(ensure_admin_exists());
        $rows = self::$db->query('SELECT username, password_hash FROM users')->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertSame('boss', $rows[0]['username']);
        $this->assertTrue(password_verify('given-pass-1', $rows[0]['password_hash']));
    }

    public function testNonEmptyDbIsLeftUntouched(): void
    {
        self::$db->prepare("INSERT INTO users (username, password_hash, role) VALUES ('existing', 'hash', 'user')")->execute();
        putenv('SHAREBOX_ADMIN_PASS=ignored-pass-1');

        $this->assertNull(ensure_admin_exists());
        $rows = self::$db->query('SELECT username, password_hash, role FROM users')->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertSame(['username' => 'existing', 'password_hash' => 'hash', 'role' => 'user'], $rows[0]);
    }
}
