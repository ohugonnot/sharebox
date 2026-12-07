<?php
// CLI worker of the subtitle pre-cache (started detached by subtitle_precache_spawn()):
//   php subtitle_precache.php PATH MTIME TRACKS_CSV DB_PATH LOCK_PATH LOG_FILE
if (PHP_SAPI !== 'cli') exit(2);
/** @var list<string> $args */
$args = $_SERVER['argv'] ?? [];
if (count($args) < 7) exit(2);
require_once __DIR__ . '/../functions.php';
$tracks = array_map('intval', array_values(array_filter(explode(',', $args[3]), fn(string $s): bool => $s !== '')));
exit(subtitle_precache_run($args[1], (int)$args[2], $tracks, $args[4], $args[5], $args[6]));
