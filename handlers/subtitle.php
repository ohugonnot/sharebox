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
$lockPath = subtitle_precache_lock_path($resolvedPath);
if (!subtitle_ondemand_allowed((int)@filesize($resolvedPath)) && !subtitle_precache_running($lockPath)) {
    // Too big for the on-demand timeout (it would cut the track and serve half of it): only the pre-cache, which has a timeout
    // sized for the file, extracts. Not respawned right after it failed (the player gets a clear error instead of an endless wait).
    if (subtitle_precache_failed($lockPath)) {
        stream_log('SUBTITLE failed (huge file, pre-cache failed) | track=' . $trackIdx . ' | ' . basename($resolvedPath));
        http_response_code(500);
        exit;
    }
    // Only a text track the probe knows is worth a whole-file read: any other index would launch a worker for nothing.
    $textTracks = [];
    $pc = $db->prepare("SELECT result FROM probe_cache WHERE path = :p AND mtime = :m");
    $pc->execute([':p' => $resolvedPath, ':m' => $mtime]);
    if ($pr = $pc->fetch()) {
        $textTracks = subtitle_precache_text_tracks(subtitle_probe_reclassify((json_decode($pr['result'], true) ?: [])['subtitles'] ?? []));
    }
    if (!in_array($trackIdx, $textTracks, true)) {
        http_response_code(404);
        exit;
    }
    if (!subtitle_precache_slot_free()) {
        http_response_code(503);
        header('Retry-After: 15');
        exit;
    }
    $want = subtitle_precache_missing($db, $resolvedPath, (int)$mtime, $textTracks);
    if (!in_array($trackIdx, $want, true)) $want[] = $trackIdx;
    @touch($lockPath);
    shell_exec(subtitle_precache_spawn_cmd($resolvedPath, (int)$mtime, $want, DB_PATH, $lockPath, ffmpeg_log_path()));
    stream_log('SUBTITLE bg-precache | tracks=' . implode(',', $want) . ' | huge file | ' . basename($resolvedPath));
}
if (subtitle_precache_running($lockPath)) {
    // Still reading the file for all the tracks: a second full read would only slow both down. The player asks again.
    stream_log('SUBTITLE busy (pre-cache running) | track=' . $trackIdx . ' | ' . basename($resolvedPath));
    http_response_code(503);
    header('Retry-After: ' . (subtitle_ondemand_allowed((int)@filesize($resolvedPath)) ? 4 : 15));
    exit;
}

// Pas de cache — extraction complète (le pré-cache background du probe n'a pas encore fini)
// Le JS affichera "Chargement sous-titres..." en attendant
// A whole-file read like the pre-cache's: it shares its slots, so that a flood of requests cannot run unbounded ffmpegs.
$extractSlot = subtitle_precache_acquire_slot();
if (!$extractSlot) {
    http_response_code(503);
    header('Retry-After: 4');
    exit;
}
stream_log('SUBTITLE extract | track=' . $trackIdx . ' | ' . basename($resolvedPath));
$logFile = ffmpeg_log_path();
ob_start();
$cmd = 'timeout ' . SUBTITLE_EXTRACT_TIMEOUT . ' ffmpeg' . ffmpeg_input_guard() . ' -i ' . escapeshellarg($resolvedPath)
    . ' -map 0:s:' . $trackIdx . ' -f webvtt pipe:1 -loglevel error 2>>' . escapeshellarg($logFile);
passthru($cmd, $rc);
$vtt = ob_get_clean();
flock($extractSlot, LOCK_UN);
fclose($extractSlot);
if ($rc !== 0) {
    // ffmpeg cut by the timeout or crashed: the output is truncated. Never hand half a subtitle to the player as if it was whole.
    stream_log('SUBTITLE extract failed | rc=' . $rc . ' | track=' . $trackIdx . ' | ' . basename($resolvedPath));
    http_response_code(500);
    exit;
}
echo $vtt;
// Ne cacher que du WebVTT valide ET complet : un ffmpeg coupé par le timeout (rc 124) ou planté laisse un fichier tronqué
if ($vtt && str_starts_with(trim($vtt), 'WEBVTT')) {
    try {
        $db->prepare("INSERT OR REPLACE INTO subtitle_cache (path, track, mtime, vtt) VALUES (:p, :t, :m, :v)")
           ->execute([':p' => $resolvedPath, ':t' => $trackIdx, ':m' => $mtime, ':v' => $vtt]);
    } catch (PDOException $e) { /* lock — recalculé au prochain appel */ }
}
exit;
