<?php
$trackIdx = max(0, (int)$_GET['subtitle']);
// Borne haute : évite de lancer ffmpeg sur des tracks inexistantes (anti-DoS)
if ($trackIdx > SUBTITLE_TRACK_MAX) { http_response_code(400); exit; }
header('Content-Type: text/vtt; charset=utf-8');
header('Cache-Control: no-store');
$mtime = filemtime($resolvedPath);

// Cache hit → retour immédiat
$cached = $db->prepare("SELECT vtt FROM subtitle_cache WHERE path = :p AND track = :t AND mtime = :m");
$cached->execute([':p' => $resolvedPath, ':t' => $trackIdx, ':m' => $mtime]);
if ($row = $cached->fetch()) {
    stream_log('SUBTITLE cache-hit | track=' . $trackIdx . ' | ' . basename($resolvedPath));
    echo $row['vtt'];
    exit;
}

// A pre-cache of all the tracks is running for this file: wait for it (bounded) instead of reading the whole file again in parallel
if (subtitle_precache_wait($db, $resolvedPath, $trackIdx, $mtime)) {
    $cached->execute([':p' => $resolvedPath, ':t' => $trackIdx, ':m' => $mtime]);
    if ($row = $cached->fetch()) {
        stream_log('SUBTITLE cache-hit after pre-cache | track=' . $trackIdx . ' | ' . basename($resolvedPath));
        echo $row['vtt'];
        exit;
    }
}
if (subtitle_precache_running(subtitle_precache_lock_path($resolvedPath))) {
    // Still reading the file for all the tracks: a second full read would only slow both down. The player asks again.
    stream_log('SUBTITLE busy (pre-cache running) | track=' . $trackIdx . ' | ' . basename($resolvedPath));
    http_response_code(503);
    header('Retry-After: 4');
    exit;
}

// Pas de cache — extraction complète (le pré-cache background du probe n'a pas encore fini)
// Le JS affichera "Chargement sous-titres..." en attendant
stream_log('SUBTITLE extract | track=' . $trackIdx . ' | ' . basename($resolvedPath));
$logFile = ffmpeg_log_path();
ob_start();
$cmd = 'timeout ' . SUBTITLE_EXTRACT_TIMEOUT . ' ffmpeg -i ' . escapeshellarg($resolvedPath)
    . ' -map 0:s:' . $trackIdx . ' -f webvtt pipe:1 -loglevel error 2>>' . escapeshellarg($logFile);
passthru($cmd, $rc);
$vtt = ob_get_clean();
echo $vtt;
// Ne cacher que du WebVTT valide ET complet : un ffmpeg coupé par le timeout (rc 124) ou planté laisse un fichier tronqué
if ($rc === 0 && $vtt && str_starts_with(trim($vtt), 'WEBVTT')) {
    try {
        $db->prepare("INSERT OR REPLACE INTO subtitle_cache (path, track, mtime, vtt) VALUES (:p, :t, :m, :v)")
           ->execute([':p' => $resolvedPath, ':t' => $trackIdx, ':m' => $mtime, ':v' => $vtt]);
    } catch (PDOException $e) { /* lock — recalculé au prochain appel */ }
}
exit;
