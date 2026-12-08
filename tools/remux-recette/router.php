<?php
/**
 * Local recette server (php -S router). Serves ONE code tree (SBR_ROOT) with a private
 * database, private slots/logs (SBR_WORK) and read-only media links:
 *   token "lib" -> /home      (library, read-only, files never written)
 *   token "syn" -> SBR_SYN    (synthetic recette files)
 * Env: SBR_ROOT, SBR_WORK, SBR_SYN, SBR_REMUX_MODE (off|optin|on, unset = no constant),
 *      SBR_REMUX_ENABLED (1/0, old boolean), SBR_REMUX_MAX_KBPS.
 * Never listens anywhere but 127.0.0.1 (see serve-local.sh).
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$root = getenv('SBR_ROOT') ?: dirname(__DIR__, 2);
$work = getenv('SBR_WORK') ?: '/var/tmp/sbr/work';
@mkdir($work, 0755, true);
define('DB_PATH', $work . '/share.db');
define('BASE_PATH', '/'); // the media links live anywhere: only a symlinked link root is refused
define('XACCEL_PREFIX', '');
define('DL_BASE_URL', '/dl/');
define('STREAM_MAX_CONCURRENT', 3);
define('STREAM_REMUX_ENABLED', getenv('SBR_REMUX_ENABLED') === '1');
if (($m = getenv('SBR_REMUX_MODE')) !== false && $m !== '') define('STREAM_REMUX_MODE', $m);
if (($k = getenv('SBR_REMUX_MAX_KBPS')) !== false && $k !== '') define('STREAM_REMUX_MAX_KBPS', (int)$k);
if (($w = getenv('SBR_SUB_WAIT')) !== false && $w !== '') define('SUBTITLE_PRECACHE_WAIT', (int)$w);
define('STREAM_LOG', $work . '/stream.log');
define('PROBE_SLOT_DIR', $work);
define('UHD_LOCK_PATH', $work . '/uhd.lock');
define('STREAM_SLOT_DIR', $work);
define('FFMPEG_HW_ACCEL', 'none');
define('ADMIN_USER', 'nobody-recette');
define('BANDWIDTH_QUOTA_TB', 100);

require_once $root . '/functions.php';
require_once $root . '/db.php';
$db = get_db();
foreach (['lib' => '/home', 'syn' => getenv('SBR_SYN') ?: ''] as $tok => $path) {
    if ($path === '' || !is_dir($path)) continue;
    $q = $db->prepare('SELECT 1 FROM links WHERE token = ? AND path = ?');
    $q->execute([$tok, $path]);
    if ($q->fetch()) continue;
    $db->prepare('DELETE FROM links WHERE token = ?')->execute([$tok]);
    $db->prepare("INSERT INTO links (token, path, name) VALUES (?, ?, ?)")->execute([$tok, $path, 'recette-' . $tok]);
}
unset($db, $q, $tok, $path);
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/(?:share/)?dl/([a-z0-9][a-z0-9-]{1,50})$#', $uri, $mm)) {
    $_GET['token'] = $mm[1];
    chdir($root);
    require $root . '/download.php';
    return true;
}
// Static files of the player (player.js, player.css...) straight from the code tree.
$f = realpath($root . '/' . basename($uri));
if ($f && str_starts_with($f, realpath($root) . '/') && is_file($f) && !str_ends_with($f, '.php')) {
    $ext = pathinfo($f, PATHINFO_EXTENSION);
    header('Content-Type: ' . (['js' => 'application/javascript', 'css' => 'text/css', 'svg' => 'image/svg+xml'][$ext] ?? 'application/octet-stream'));
    readfile($f);
    return true;
}
http_response_code(404);
