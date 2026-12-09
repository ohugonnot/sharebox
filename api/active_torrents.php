<?php
require_once __DIR__ . "/auth_check.php";
/**
 * Active torrents for the dashboard, from rTorrent (SCGI socket) or qBittorrent (web API).
 */
require_once __DIR__ . '/dashboard_helpers.php';
require_once __DIR__ . '/../functions.php';

$qbittorrentConfigured = defined('QBITTORRENT_URL');
if (!$qbittorrentConfigured) {
    define('QBITTORRENT_URL', 'http://localhost:8181');
}

/**
 * Retourne la liste des torrents actifs depuis qBittorrent.
 * @return array<string, mixed>
 */
function get_torrents_from_qbittorrent(string $baseUrl = QBITTORRENT_URL): array
{
    if ($baseUrl === '') {
        return ['downloads' => [], 'uploads' => []];
    }

    // Login + fetch via curl (file_get_contents a un bug IPv6 timeout de 3s)
    $sidFile = sys_get_temp_dir() . '/sb_qb_sid.txt';
    $sid = '';
    if (file_exists($sidFile) && (time() - filemtime($sidFile)) < 1800) {
        $sid = trim(file_get_contents($sidFile));
    }

    // Essayer avec le SID caché, re-login si échec
    $json = false;
    if ($sid !== '') {
        $ch = curl_init($baseUrl . '/api/v2/torrents/info');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3,
            CURLOPT_COOKIE => "SID=$sid"]);
        $json = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 403) { $json = false; $sid = ''; }
    }

    // Re-login si nécessaire
    if ($json === false || $sid === '') {
        $ch = curl_init($baseUrl . '/api/v2/auth/login');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3,
            CURLOPT_POST => true, CURLOPT_HEADER => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'username' => defined('QBITTORRENT_USER') ? QBITTORRENT_USER : 'admin',
                'password' => defined('QBITTORRENT_PASS') ? QBITTORRENT_PASS : 'adminadmin',
            ])]);
        $resp = curl_exec($ch);
        curl_close($ch);
        if ($resp === false) {
            return ['downloads' => [], 'uploads' => [], 'error' => 'qBittorrent unavailable'];
        }
        if (preg_match('/SID=([^;\s]+)/', $resp, $m)) {
            $sid = $m[1];
            @file_put_contents($sidFile, $sid);
        } else {
            return ['downloads' => [], 'uploads' => [], 'error' => 'auth failed'];
        }

        $ch = curl_init($baseUrl . '/api/v2/torrents/info');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3,
            CURLOPT_COOKIE => "SID=$sid"]);
        $json = curl_exec($ch);
        curl_close($ch);
    }
    if ($json === false) {
        return ['downloads' => [], 'uploads' => [], 'error' => 'API error'];
    }

    $torrents = json_decode($json, true);
    if (!is_array($torrents)) {
        return ['downloads' => [], 'uploads' => [], 'error' => 'invalid response'];
    }

    $rows = [];
    foreach ($torrents as $t) {
        $rows[] = [
            'name'      => $t['name'] ?? '?',
            'up_rate'   => (int)($t['upspeed'] ?? 0),
            'down_rate' => (int)($t['dlspeed'] ?? 0),
            'progress'  => round(($t['progress'] ?? 0) * 100, 1),
        ];
    }
    return summarize_torrents($rows);
}

/**
 * Lists the active torrents of the rTorrent instance behind an SCGI socket.
 * @return array<string, mixed>
 */
function get_torrents_from_rtorrent(string $sockPath): array
{
    $request = '<?xml version="1.0"?><methodCall><methodName>d.multicall2</methodName><params>'
        . '<param><value><string></string></value></param>'
        . '<param><value><string>main</string></value></param>';
    foreach (['d.name=', 'd.up.rate=', 'd.down.rate=', 'd.completed_bytes=', 'd.size_bytes='] as $field) {
        $request .= '<param><value><string>' . $field . '</string></value></param>';
    }
    $request .= '</params></methodCall>';

    $response = rtorrent_scgi_call($sockPath, $request);
    if ($response === null) {
        return ['downloads' => [], 'uploads' => [], 'error' => 'rTorrent unavailable'];
    }
    // Debian's php-fpm ships without php-xml, so the reply is read with a regex.
    if (str_contains($response, '<fault>')
        || !str_contains($response, '<methodResponse>')
        || preg_match_all('#<(string|i4|i8|int)>(.*?)</\1>|<string\s*/>#s', $response, $m) === false
        || count($m[0]) % 5 !== 0) {
        return ['downloads' => [], 'uploads' => [], 'error' => 'invalid response'];
    }

    $rows = [];
    foreach (array_chunk($m[2], 5) as [$name, $up, $down, $completed, $size]) {
        $rows[] = [
            'name'      => html_entity_decode($name, ENT_QUOTES | ENT_XML1, 'UTF-8'),
            'up_rate'   => (int)$up,
            'down_rate' => (int)$down,
            'progress'  => (int)$size > 0 ? round((int)$completed / (int)$size * 100, 1) : 0.0,
        ];
    }
    return summarize_torrents($rows);
}

function rtorrent_scgi_call(string $sockPath, string $body): ?string
{
    $conn = @stream_socket_client('unix://' . $sockPath, $errno, $errstr, 3);
    if ($conn === false) {
        return null;
    }
    stream_set_timeout($conn, 3);
    $headers = "CONTENT_LENGTH\0" . strlen($body) . "\0SCGI\0" . "1\0";
    fwrite($conn, strlen($headers) . ':' . $headers . ',' . $body);
    $response = stream_get_contents($conn);
    $timedOut = stream_get_meta_data($conn)['timed_out'];
    fclose($conn);
    if ($response === false || $timedOut) {
        return null;
    }
    $headerEnd = strpos($response, "\r\n\r\n");
    return $headerEnd === false ? $response : substr($response, $headerEnd + 4);
}

/**
 * @param list<array{name: string, up_rate: int, down_rate: int, progress: float}> $rows
 * @return array<string, mixed>
 */
function summarize_torrents(array $rows): array
{
    $downloads = [];
    $uploads   = [];

    foreach ($rows as $row) {
        $name      = $row['name'];
        $up_rate   = $row['up_rate'];
        $down_rate = $row['down_rate'];
        $progress  = $row['progress'];

        // Seuil : 50 KB/s minimum pour apparaître
        if ($down_rate > 51200) {
            $downloads[] = [
                'name'     => $name,
                'down_mbs' => round($down_rate / 1048576, 2),
                'progress' => $progress,
            ];
        }
        if ($up_rate > 51200) {
            $uploads[] = [
                'name'   => $name,
                'up_mbs' => round($up_rate / 1048576, 2),
            ];
        }
    }

    usort($downloads, fn($a, $b) => $b['down_mbs'] <=> $a['down_mbs']);
    usort($uploads,   fn($a, $b) => $b['up_mbs']   <=> $a['up_mbs']);

    return ['downloads' => $downloads, 'uploads' => $uploads];
}

// Sortie HTTP uniquement si appelé directement
if (php_sapi_name() !== 'cli') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    // Cache 5s pour éviter de spammer l'API qBittorrent
    $cacheFile = sys_get_temp_dir() . '/sb_active_torrents.json';
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 5) {
        readfile($cacheFile);
        exit;
    }
    // rTorrent first when its socket is on disk: a QBITTORRENT_URL may be left over from an old setup.
    // rTorrent leaves the socket behind when it stops, so a configured qBittorrent still gets its turn.
    $rtSock = defined('RTORRENT_SOCK') ? RTORRENT_SOCK : '';
    $torrents = $rtSock !== '' && file_exists($rtSock) ? get_torrents_from_rtorrent($rtSock) : null;
    if ($torrents === null || (($torrents['error'] ?? '') === 'rTorrent unavailable' && $qbittorrentConfigured)) {
        $torrents = get_torrents_from_qbittorrent();
    }
    $json = json_encode($torrents);
    @file_put_contents($cacheFile, $json);
    echo $json;
}
