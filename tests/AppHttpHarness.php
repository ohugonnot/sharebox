<?php

require_once __DIR__ . '/ComicFixtures.php';

/**
 * Boots the real app (login, admin, ctrl, api/*, download) behind php -S on a throwaway
 * database, and sends it real HTTP requests with cookies, headers and JSON bodies.
 */
class AppHttpHarness
{
    /** @var resource|null */
    private $proc = null;
    private string $base = '';
    public string $work = '';

    /** Returns null when the server cannot start (the caller skips the test). */
    public static function start(): ?self
    {
        $h = new self();
        return $h->boot() ? $h : null;
    }

    private function boot(): bool
    {
        $shm = is_writable('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $this->work = $shm . '/sb_app_' . bin2hex(random_bytes(6));
        mkdir($this->work . '/media', 0755, true);

        $vars = var_export([
            'db' => $this->work . '/db.sqlite',
            'root' => realpath(__DIR__ . '/..'),
            'media' => $this->work . '/media/',
            'extra' => $this->work . '/extra.php',
        ], true);
        // extra.php: per-test constants (TRUSTED_AUTH_HEADER...), read at every request.
        file_put_contents($this->work . '/router.php', <<<PHP
        <?php
        \$c = $vars;
        ini_set('display_errors', '0');
        define('DB_PATH', \$c['db']);
        define('BASE_PATH', \$c['media']);
        define('XACCEL_PREFIX', '');
        define('DL_BASE_URL', '/dl/');
        define('STREAM_LOG', false);
        define('STREAM_REMUX_ENABLED', false);
        if (is_file(\$c['extra'])) require \$c['extra'];
        \$path = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (preg_match('#^/dl/([^/]+)\$#', \$path, \$m)) {
            \$_GET['token'] = \$m[1];
            require \$c['root'] . '/download.php';
            return;
        }
        if (preg_match('#^/((ctrl|admin|login|logout|index)|api/[a-z_]+)\\.php\$#', \$path)) {
            chdir(\$c['root']);
            require \$c['root'] . \$path;
            return;
        }
        http_response_code(404);
        PHP);

        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            $this->stop();
            return false;
        }
        $port = (int)explode(':', stream_socket_get_name($probe, false))[1];
        fclose($probe);

        // sendmail_path swallows mail(): on a machine with a working MTA, send_email would otherwise mail friend@example.com for real.
        $cmd = sprintf('exec env SHAREBOX_ADMIN_PASS=unused-admin-pass %s -d sys_temp_dir=%s -d session.save_path=%s -d %s -S 127.0.0.1:%d %s',
            escapeshellarg(PHP_BINARY), escapeshellarg($this->work), escapeshellarg($this->work),
            escapeshellarg('sendmail_path=cat >/dev/null'), $port, escapeshellarg($this->work . '/router.php'));
        $this->proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
        $this->base = "http://127.0.0.1:$port";

        $up = false;
        for ($i = 0; $i < 50 && !$up; $i++) {
            $fp = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
            if ($fp) { fclose($fp); $up = true; } else { usleep(100000); }
        }
        if (!$up) {
            $this->stop();
            return false;
        }

        // The first request creates the schema (and a bootstrap admin, replaced by the test's users).
        $this->request('GET', '/login.php');
        $this->db()->exec('DELETE FROM users');
        return true;
    }

    public function url(string $path): string
    {
        return $this->base . $path;
    }

    public function stop(): void
    {
        if (is_resource($this->proc)) {
            $s = proc_get_status($this->proc);
            if ($s['running']) {
                @posix_kill($s['pid'], SIGTERM);
                for ($i = 0; $i < 20 && proc_get_status($this->proc)['running']; $i++) usleep(50000);
                if (proc_get_status($this->proc)['running']) @posix_kill($s['pid'], SIGKILL);
            }
            proc_close($this->proc);
        }
        if ($this->work !== '') ComicFixtures::rmrf($this->work);
    }

    public function db(): PDO
    {
        $db = new PDO('sqlite:' . $this->work . '/db.sqlite');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA busy_timeout=10000');
        return $db;
    }

    public function addUser(string $username, string $password, string $role = 'user', int $private = 0): void
    {
        $this->db()->prepare("INSERT INTO users (username, password_hash, role, private) VALUES (?, ?, ?, ?)")
            ->execute([$username, password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]), $role, $private]);
    }

    public function setConfig(string $phpCode): void
    {
        file_put_contents($this->work . '/extra.php', "<?php\n" . $phpCode);
    }

    /**
     * @param array<string,string> $headers  header name => value
     * @return array{code:int, headers:array<int,string>, body:string}
     */
    public function request(string $method, string $path, array $headers = [], ?string $body = null): array
    {
        $ch = curl_init($this->base . $path);
        $lines = [];
        $out = [];
        foreach ($headers as $k => $v) $out[] = "$k: $v";
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $out,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$lines) { $lines[] = rtrim($line); return strlen($line); },
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $respBody = (string)curl_exec($ch);
        return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'headers' => $lines, 'body' => $respBody];
    }

    /** @param array<string,mixed> $json */
    public function postJson(string $path, array $json, string $cookie): array
    {
        return $this->request('POST', $path, ['Cookie' => $cookie, 'Content-Type' => 'application/json'], json_encode($json));
    }

    /** @return string "PHPSESSID=..." for a logged-in session, '' when the login fails */
    public function login(string $username, string $password): string
    {
        $r = $this->request('POST', '/login.php', ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['username' => $username, 'password' => $password]));
        return self::cookieFrom($r) ?? '';
    }

    public static function cookieFrom(array $response): ?string
    {
        foreach ($response['headers'] as $line) {
            if (preg_match('/^Set-Cookie:\s*(PHPSESSID=[^;]+)/i', $line, $m)) return $m[1];
        }
        return null;
    }

    /** The CSRF token the logged-in page exposes to its own scripts. */
    public function csrf(string $cookie): string
    {
        $r = $this->request('GET', '/admin.php', ['Cookie' => $cookie]);
        preg_match('/name="csrf-token" content="([0-9a-f]+)"/', $r['body'], $m);
        return $m[1] ?? '';
    }

    public static function header(array $response, string $name): ?string
    {
        foreach ($response['headers'] as $line) {
            if (stripos($line, $name . ':') === 0) return trim(substr($line, strlen($name) + 1));
        }
        return null;
    }
}
