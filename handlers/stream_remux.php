<?php
$mime = get_stream_mime(strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION)));
if (!$mime || !str_starts_with($mime, 'video/')) {
    http_response_code(415);
    echo json_encode(['error' => 'not_video']);
    exit;
}
set_time_limit(0);
ob_implicit_flush(true);
if (ob_get_level()) ob_end_flush();
header('Content-Type: video/mp4');
header('Content-Disposition: inline');
header('X-Accel-Buffering: no');
header('Cache-Control: no-cache');
header('Accept-Ranges: none');
// On HEAD, PHP drops the body without any failed write: ffmpeg would run until the end of the film.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
$logFile = ffmpeg_log_path();
$hasAudio = hasAudioTrack($db, $resolvedPath);
// The video is copied, so the stream can only begin on a keyframe: the server computes where (previous keyframe,
// plus the margin ffmpeg needs to land on it) and the player asked for the same point beforehand (keyframe.php).
// Unknown start = no guess: 503, the player's cascade moves on to transcoding.
$remuxSs = null;
$remuxAudioSs = null;
$remuxInfo = null;
$unknown = static function (string $why) use ($startSec, $resolvedPath): never {
    stream_log('REMUX start unknown | start=' . $startSec . ' | ' . $why . basename($resolvedPath));
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'remux_start_unknown']);
    exit;
};
if ($startSec > 0) {
    $probeFp = acquireProbeSlot();
    if ($probeFp) {
        try { $remuxInfo = remux_start_info($resolvedPath, (float)$startSec); } finally { releaseProbeSlot($probeFp); }
    }
    if ($remuxInfo === null) $unknown('');
    $remuxSs = $remuxInfo['ss'];
    $remuxAudioSs = $remuxInfo['offsetPrev'];
} else {
    // From the beginning: the probe cache (or one lookup) says whether the file hides its B-frame reordering (the stream then
    // needs the dts shift and a delayed input) and refuses it when the repair cannot be guaranteed (the player transcodes).
    $zero = remux_zero_start($db, $resolvedPath);
    if ($zero['verdict'] === 'refused') $unknown('reorder | ');
    // No answer (ffprobe silent, no slot): the file may hide its reordering, which the plain command would serve 458 ms late with a
    // hole in the sound (measured): unknown, the player transcodes this start.
    if ($zero['verdict'] === 'failed') $unknown('lookup failed | ');
    $remuxInfo = $zero['info'];
}
stream_log('REMUX start | audio=' . $audioTrack . ' hasAudio=' . ($hasAudio ? 'yes' : 'no') . ' start=' . $startSec
    . ($remuxSs !== null ? ' ss=' . $remuxSs : '') . ($remuxInfo !== null && ($remuxInfo['reorder'] ?? 'none') === 'fix' ? ' reorder=fix shift=' . $remuxInfo['dtsShift'] : '') . ' | ' . basename($resolvedPath));
$cmd = buildRemuxCmd($resolvedPath, $audioTrack, $hasAudio, $remuxSs, $logFile, '', $remuxAudioSs, $remuxInfo);
[$slotFp, $queued] = acquireStreamSlot();
if ($queued) { stream_log('REMUX queued | ' . basename($resolvedPath)); header('X-Stream-Queued: 1'); }
$shellPid = null;
register_shutdown_function(function() use (&$slotFp, &$shellPid, &$proc, &$pipes) {
    // Kill process group to terminate ffmpeg even behind shell wrapper
    if ($shellPid) { @posix_kill(-$shellPid, SIGTERM); @posix_kill($shellPid, SIGTERM); }
    releaseStreamSlot($slotFp);
    // Client gone mid-echo: PHP frees $proc without waiting. The zombie left behind keeps
    // busybox `timeout` (Docker image) asleep for 4 h, since its watchdog still sees the pid.
    if (is_resource($proc)) { fclose($pipes[1]); proc_close($proc); }
});
warmFileCache($resolvedPath);
$proc = proc_open($cmd, [1 => ['pipe', 'w']], $pipes);
if (!is_resource($proc)) {
    stream_log('REMUX proc_open failed | ' . basename($resolvedPath));
    exit;
}
$shellPid = proc_get_status($proc)['pid'];
stream_set_timeout($pipes[1], 60);
while (!feof($pipes[1])) {
    $chunk = fread($pipes[1], 65536);
    if ($chunk === false || $chunk === '' || connection_aborted()) break;
    $meta = stream_get_meta_data($pipes[1]);
    if ($meta['timed_out']) { stream_log('REMUX pipe timeout — aborting'); break; }
    echo $chunk;
}
fclose($pipes[1]);
$status = proc_get_status($proc);
if ($status['running']) proc_terminate($proc, 15);
proc_close($proc);
$shellPid = null;
// Slot released by shutdown function
exit;
