<?php
$mime = get_stream_mime(strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION)));
if (!$mime || !str_starts_with($mime, 'video/')) {
    http_response_code(415);
    echo json_encode(['error' => 'not_video']);
    exit;
}
$uhdHolder = uhdHolderId();

// Sonde du player : dit si un AUTRE spectateur tient le verrou, sans lancer ffmpeg.
if (isset($_GET['slotcheck'])) {
    header('Content-Type: application/json');
    // Sonde interdite ici : cet endpoint est atteignable sans authentification et
    // ne sert qu'à formuler un message, pas à décider. Une rafale de requêtes ne
    // doit pas déclencher autant d'ffprobe sur le disque partagé.
    $probeUHD = isUHDFile($db, $resolvedPath, false);
    // `busy` reste couplé au fichier interrogé : découplé, l'endpoint dirait à
    // n'importe quel porteur de lien si quelqu'un d'autre regarde du lourd.
    echo json_encode(['uhd' => $probeUHD, 'busy' => $probeUHD && uhdSlotBusy($uhdHolder)]);
    exit;
}

// On HEAD, PHP drops the body without any failed write: the client leaving is never seen
// and ffmpeg would run until the end of the film. Must stay before acquireUHDSlot().
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    header('Content-Type: video/mp4');
    exit;
}

// Un seul spectateur en UHD à la fois : deux transcodes 2160p concurrents
// tombent tous les deux sous le temps réel. Refus immédiat plutôt que file
// d'attente — le player propose le téléchargement à la place.
$uhdFp = null;
if (isUHDFile($db, $resolvedPath)) {
    $uhdFp = acquireUHDSlot($uhdHolder);
    if ($uhdFp === null) {
        stream_log('TRANSCODE refused | UHD slot busy | ' . basename($resolvedPath));
        http_response_code(503);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'uhd_busy']);
        exit;
    }
}
set_time_limit(0);
ob_implicit_flush(true);
if (ob_get_level()) ob_end_flush();
$quality = isset($_GET['quality']) ? (int)$_GET['quality'] : 720;
$quality = validateQuality($quality);
$filterMode = isset($_GET['filter']) ? $_GET['filter'] : 'none';
$filterMode = validateFilterMode($filterMode);
// Auto-détection HDR si aucun filtre spécifié
if ($filterMode === 'none' && isHDRFile($db, $resolvedPath)) {
    $filterMode = 'hdr';
}
$burnSub = validateBurnSub(isset($_GET['burnSub']) ? (int)$_GET['burnSub'] : -1, getSubtitleCount($db, $resolvedPath));
header('Content-Type: video/mp4');
header('Content-Disposition: inline');
header('X-Accel-Buffering: no');
header('Cache-Control: no-cache');
header('Accept-Ranges: none');
$logFile = ffmpeg_log_path();
$ua = $_SERVER['HTTP_USER_AGENT'] ?? '-';
$isSafari = str_contains($ua, 'Safari') && !str_contains($ua, 'Chrome');
stream_log('TRANSCODE | ' . ($isSafari ? '[Safari] ' : '') . 'UA=' . substr($ua, 0, 80));
$hwEncoder = detect_hw_encoder();
$logLabel = $burnSub >= 0 ? 'TRANSCODE+SUB' : 'TRANSCODE';
stream_log($logLabel . ' start | quality=' . $quality . 'p filter=' . $filterMode . ' audio=' . $audioTrack . ($burnSub >= 0 ? ' burnSub=' . $burnSub : '') . ' start=' . $startSec . ' hw=' . $hwEncoder . ' | ' . basename($resolvedPath));
$hasAudio = hasAudioTrack($db, $resolvedPath);

$threadCaps = ffmpegThreadCaps($uhdFp !== null || $filterMode === 'hdr');
$buildTranscodeCmd = function(string $enc) use ($resolvedPath, $seekArgBefore, $hasAudio, $quality, $audioTrack, $burnSub, $filterMode, $logFile, $threadCaps): string {
    if ($hasAudio) {
        $fc = buildFilterGraph($quality, $audioTrack, $burnSub, $filterMode, $enc);
        return buildFfmpegInputArgs($resolvedPath, $seekArgBefore, $enc, $threadCaps)
            . ' -filter_complex ' . $fc . ' -map "[v]" -map "[a]" -dn'
            . buildFfmpegCodecArgs(250, $filterMode === 'hdr', false, $enc) . buildFmp4MuxerArgs()
            . ' -f mp4 -y pipe:1 -loglevel error 2>>' . escapeshellarg($logFile);
    }
    // Fichier sans piste audio — video-only transcode (toujours software)
    $scaleFilter = 'scale=-2:\'min(' . $quality . ',ih)\':flags=lanczos,format=yuv420p';
    return buildFfmpegInputArgs($resolvedPath, $seekArgBefore, 'none', $threadCaps)
        . ' -vf ' . escapeshellarg($scaleFilter) . ' -an -dn'
        . ' -c:v libx264 -preset ' . FFMPEG_PRESET . ' -crf ' . FFMPEG_CRF . ' -threads ' . FFMPEG_THREADS
        . buildFmp4MuxerArgs()
        . ' -f mp4 -y pipe:1 -loglevel error 2>>' . escapeshellarg($logFile);
};

$cmd = $buildTranscodeCmd($hwEncoder);

[$slotFp, $queued] = acquireStreamSlot();
if ($queued) { stream_log('TRANSCODE queued | ' . basename($resolvedPath)); header('X-Stream-Queued: 1'); }
$shellPid = null;
register_shutdown_function(function() use (&$slotFp, &$uhdFp, &$shellPid, &$proc, &$pipes) {
    // Kill process group to terminate ffmpeg even behind shell wrapper
    if ($shellPid) { @posix_kill(-$shellPid, SIGTERM); @posix_kill($shellPid, SIGTERM); }
    releaseStreamSlot($slotFp);
    releaseStreamSlot($uhdFp);
    // Client gone mid-echo: PHP frees $proc without waiting. The zombie left behind keeps
    // busybox `timeout` (Docker image) asleep for 4 h, since its watchdog still sees the pid.
    if (is_resource($proc)) { fclose($pipes[1]); proc_close($proc); }
});
warmFileCache($resolvedPath);
$proc = proc_open($cmd, [1 => ['pipe', 'w']], $pipes);
// Known before the first wait below: the shutdown function must be able to kill ffmpeg
// if the script ends while stream_select is still blocking.
$shellPid = is_resource($proc) ? (proc_get_status($proc)['pid'] ?: null) : null;

// Right after proc_open a failing encoder has not exited yet: the first read decides.
$firstChunk = '';
if ($hwEncoder !== 'none') {
    $hwFailed = !is_resource($proc);
    if (!$hwFailed) {
        $readable = [$pipes[1]]; $noWrite = $noExcept = null;
        // Readable means data or EOF. Same 60 s limit as the read loop below: a shorter wait
        // only moved a late failure past the check, into an empty 200.
        if (stream_select($readable, $noWrite, $noExcept, 60) > 0) {
            $firstChunk = (string)fread($pipes[1], 65536);
            $hwFailed = $firstChunk === '' && feof($pipes[1]);
        }
    }
    if ($hwFailed) {
        stream_log($logLabel . ' GPU encode failed (hw=' . $hwEncoder . '), retrying software | ' . basename($resolvedPath));
        $shellPid = null;
        if (is_resource($proc)) {
            fclose($pipes[1]);
            proc_close($proc);
        }
        $hwEncoder = 'none';
        $cmd = $buildTranscodeCmd('none');
        $proc = proc_open($cmd, [1 => ['pipe', 'w']], $pipes);
        $shellPid = is_resource($proc) ? (proc_get_status($proc)['pid'] ?: null) : null;
    }
}

if (!is_resource($proc)) {
    stream_log('TRANSCODE proc_open failed | ' . basename($resolvedPath));
    exit;
}
stream_set_timeout($pipes[1], 60);
if ($firstChunk !== '') echo $firstChunk;
while (!feof($pipes[1])) {
    $chunk = fread($pipes[1], 65536);
    if ($chunk === false || $chunk === '' || connection_aborted()) break;
    $meta = stream_get_meta_data($pipes[1]);
    if ($meta['timed_out']) { stream_log('TRANSCODE pipe timeout — aborting'); break; }
    echo $chunk;
}
fclose($pipes[1]);
$status = proc_get_status($proc);
if ($status['running']) proc_terminate($proc, 15);
proc_close($proc);
$shellPid = null;
// Slot released by shutdown function
exit;
