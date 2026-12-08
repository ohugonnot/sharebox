<?php
/**
 * Authentification PHP pour ShareBox
 * - require_auth() : redirige vers login si pas connecté
 * - Brute-force protection : AUTH_LOGIN_MAX_ATTEMPTS tentatives max par IP / 15 min (share_attempt)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

// Every session_start() of the app runs after this file is loaded.
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
    ]);
}

// Here and not only in nginx: old bare-metal installs and Apache do not get the nginx headers.
// Referrer-Policy keeps share tokens out of the Referer sent to the poster CDN.
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

/**
 * Stores a user in the session. The password fingerprint ties the session to the
 * password it was opened with: a reset by anyone closes it (see auth_revalidate_session).
 * @param array<string,mixed> $user a users row
 */
function auth_set_session(array $user): void {
    $_SESSION['sharebox_user'] = $user['username'];
    $_SESSION['sharebox_role'] = $user['role'];
    $_SESSION['sharebox_private'] = (int)($user['private'] ?? 0);
    $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
    $_SESSION['fingerprint'] = hash('sha256', $user['password_hash']);
}

/** Drops the login only: per-link password flags (share_auth_*) stay. */
function auth_clear_session(): void {
    foreach (['sharebox_user', 'sharebox_role', 'sharebox_private', 'csrf_token', 'fingerprint'] as $key) {
        unset($_SESSION[$key]);
    }
}

/**
 * Re-reads the user on every request: a deleted user or a changed password ends the
 * session, a changed role or privacy flag applies at once.
 * A session without fingerprint (opened before this check existed) counts as changed.
 */
function auth_revalidate_session(): void {
    if (empty($_SESSION['sharebox_user'])) return;
    $stmt = get_db()->prepare("SELECT role, private, password_hash FROM users WHERE username = ?");
    $stmt->execute([$_SESSION['sharebox_user']]);
    $user = $stmt->fetch();
    $stmt->closeCursor();
    if (!$user || !hash_equals(hash('sha256', $user['password_hash']), (string)($_SESSION['fingerprint'] ?? ''))) {
        auth_clear_session();
        return;
    }
    $_SESSION['sharebox_role'] = $user['role'];
    $_SESSION['sharebox_private'] = (int)$user['private'];
}

function require_auth(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    // ── Trusted header auth (Apache Digest, reverse proxy, etc.) ────────
    if (defined('TRUSTED_AUTH_HEADER') && TRUSTED_AUTH_HEADER !== '') {
        $remoteUser = $_SERVER[TRUSTED_AUTH_HEADER] ?? '';
        if ($remoteUser !== '') {
            // Sanitize username
            $remoteUser = preg_replace('/[^a-z0-9_-]/i', '', $remoteUser);

            // If session already set for this user, nothing to do
            if (($_SESSION['sharebox_user'] ?? '') === $remoteUser) {
                auth_revalidate_session();
                if (!empty($_SESSION['sharebox_user'])) {
                    return;
                }
            }

            // Auto-provision user in DB if not exists
            $db = get_db();
            $stmt = $db->prepare("SELECT * FROM users WHERE username = ?");
            $stmt->execute([$remoteUser]);
            $user = $stmt->fetch();

            $isAdmin = defined('ADMIN_USER') && $remoteUser === ADMIN_USER;

            if (!$user) {
                // Auto-create user — admin if ADMIN_USER matches, else regular user
                $role = $isAdmin ? 'admin' : 'user';
                $db->prepare("INSERT INTO users (username, password_hash, role, private) VALUES (?, ?, ?, 0)")
                   ->execute([$remoteUser, password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT), $role]);
                $stmt = $db->prepare("SELECT * FROM users WHERE username = ?");
                $stmt->execute([$remoteUser]);
                $user = $stmt->fetch();
            }

            // Create session
            session_regenerate_id(true);
            auth_set_session($user);

            log_activity('login_trusted', $user['username'], $_SERVER['REMOTE_ADDR'] ?? null,
                        'header=' . TRUSTED_AUTH_HEADER);
            return;
        }
    }

    // ── Standard session check ──────────────────────────────────────────
    auth_revalidate_session();
    if (empty($_SESSION['sharebox_user'])) {
        header('Location: /share/login.php');
        exit;
    }
}

/** $allowHeader = false: the session only, for routes with no HTTP auth in front (/dl/). */
function is_logged_in(bool $allowHeader = true): bool {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    // First, so that a stale session counts as "not set" for the header branch below.
    auth_revalidate_session();

    // Trusted header: auto-provision session if not set
    if ($allowHeader && defined('TRUSTED_AUTH_HEADER') && TRUSTED_AUTH_HEADER !== '') {
        $remoteUser = $_SERVER[TRUSTED_AUTH_HEADER] ?? '';
        if ($remoteUser !== '' && empty($_SESSION['sharebox_user'])) {
            require_auth(); // This will create the session
            return true;
        }
    }

    return !empty($_SESSION['sharebox_user']);
}

function get_current_user_name(): ?string {
    return $_SESSION['sharebox_user'] ?? null;
}

function is_admin(bool $allowHeader = true): bool {
    return is_logged_in($allowHeader) && (($_SESSION['sharebox_role'] ?? '') === 'admin');
}

/** Client key for rate limiting: REMOTE_ADDR only (forwarded headers are spoofable); IPv6 is cut to its /64. */
function rate_limit_ip(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $bin = @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16 && !str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
        return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8));
    }
    return $ip;
}

/** Counts one password attempt for (token, ip) in a fixed window; returns the new count. */
function share_attempt(string $token, string $ip): int {
    $db = get_db();
    $now = time();
    $cutoff = $now - AUTH_LOCKOUT_WINDOW;
    // One transaction: the write lock is held until the read, so a parallel request cannot bump the count in between.
    $db->beginTransaction();
    try {
        $db->prepare("
            INSERT INTO share_attempts (token, ip, count, first_ts) VALUES (:t, :ip, 1, :now)
            ON CONFLICT(token, ip) DO UPDATE SET
                count = CASE WHEN first_ts <= :cutoff THEN 1 ELSE count + 1 END,
                first_ts = CASE WHEN first_ts <= :cutoff THEN :now ELSE first_ts END
        ")->execute([':t' => $token, ':ip' => $ip, ':now' => $now, ':cutoff' => $cutoff]);
        $stmt = $db->prepare("SELECT count FROM share_attempts WHERE token = :t AND ip = :ip");
        $stmt->execute([':t' => $token, ':ip' => $ip]);
        $count = (int)$stmt->fetchColumn();
        $stmt->closeCursor(); // an open cursor makes later writes fail with "database is locked"
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if (mt_rand(0, 99) === 0) {
        $db->prepare("DELETE FROM share_attempts WHERE first_ts <= :cutoff")->execute([':cutoff' => $cutoff]);
    }
    return $count;
}

function clear_share_attempts(string $token, string $ip): void {
    get_db()->prepare("DELETE FROM share_attempts WHERE token = :t AND ip = :ip")->execute([':t' => $token, ':ip' => $ip]);
}

/**
 * Ensure at least one admin user exists (first-run bootstrap).
 * Uses SHAREBOX_ADMIN_USER / SHAREBOX_ADMIN_PASS env vars, or defaults to admin + random password.
 * Returns the generated password, or null when none was generated.
 */
function ensure_admin_exists(): ?string {
    $db = get_db();
    $count = (int)$db->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ($count === 0) {
        $user = getenv('SHAREBOX_ADMIN_USER') ?: 'admin';
        $pass = getenv('SHAREBOX_ADMIN_PASS') ?: bin2hex(random_bytes(8));
        $db->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, ?, 'admin')")
           ->execute([$user, password_hash($pass, PASSWORD_BCRYPT)]);
        if (!getenv('SHAREBOX_ADMIN_PASS')) {
            // Not in error_log: the web server log is readable by other groups.
            $file = initial_admin_password_file();
            $saved = write_private_file($file, $pass . "\n");
            // An unwritable data dir must not lock the admin out: log the password as the last resort.
            error_log($saved
                ? "ShareBox: admin user '$user' created, its password is in $file"
                : "ShareBox: admin user '$user' created with password: $pass ($file is not writable)");
            return $pass;
        }
    }
    return null;
}

// Temp file then rename: a reader never sees a half-written password.
function write_private_file(string $file, string $content): bool {
    $oldUmask = umask(077);
    $tmp = @tempnam(dirname($file), '.sb_tmp_');
    umask($oldUmask);
    if ($tmp === false) return false;
    if (@file_put_contents($tmp, $content) === false || !@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function initial_admin_password_file(): string {
    return dirname(DB_PATH) . '/initial-admin-password';
}

// The file goes once it opens no account any more (docker/entrypoint.sh also drops an empty one).
// Called when a password changes, not per request: it costs one bcrypt check per user.
function retire_initial_admin_password(): void {
    $file = initial_admin_password_file();
    $saved = is_file($file) ? @file_get_contents($file) : false;
    if ($saved === false) return;
    $saved = rtrim($saved, "\r\n");
    if ($saved === '') return;
    foreach (get_db()->query("SELECT password_hash FROM users")->fetchAll(PDO::FETCH_COLUMN) as $hash) {
        if (password_verify($saved, $hash)) return;
    }
    @unlink($file);
}
