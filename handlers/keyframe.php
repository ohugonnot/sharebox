<?php
// Where does a remuxed stream asked at T really start? (Remux copies the video: it can only begin on a keyframe.)
//   ?keyframe=T&mode=remux -> {"ok":true,"prev":K,"next":K2|null,"offsetPrev":..,"offsetNext":..|null,"delay":..}
//   ?keyframe=T            -> {"ok":true,"pts":K,...}  (legacy contract, the player no longer calls it; same real keyframe)
// Unknown (probe slot busy, timeout, no keyframe found, file still being written) -> {"ok":false}: never the requested
// value passed off as the answer. All times are player time (pts - format start_time).
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (remux_mode() === 'off') {
    // Nothing to look up when the remux is switched off: no ffprobe, no slot (a share token can reach this endpoint).
    echo json_encode(['ok' => false, 'reason' => 'disabled']);
    exit;
}
$seekSec = min(86400.0, max(0.0, (float)($_GET['keyframe'] ?? 0)));
$kfInfo = null;
$kfReason = 'busy';
$probeFp = acquireProbeSlot();
if ($probeFp) {
    $kfReason = 'unknown';
    try {
        $kfInfo = remux_start_info($resolvedPath, $seekSec, true);
    } finally {
        releaseProbeSlot($probeFp);
    }
}
if ($kfInfo === null) {
    stream_log('KEYFRAME lookup failed | ' . basename($resolvedPath) . ' | seek=' . round($seekSec, 1) . ' | ' . $kfReason);
    echo json_encode(['ok' => false, 'reason' => $kfReason]);
    exit;
}
stream_log('KEYFRAME lookup | ' . basename($resolvedPath) . ' | seek=' . round($seekSec, 1) . ' → prev=' . $kfInfo['prev'] . ' next=' . ($kfInfo['next'] ?? '-') . ' delay=' . $kfInfo['delay']);
if (($_GET['mode'] ?? '') === 'remux') {
    echo json_encode(['ok' => true] + $kfInfo);
} else {
    echo json_encode(['ok' => true, 'pts' => $kfInfo['prev']] + $kfInfo);
}
exit;
