<?php
header('Content-Type: application/json; charset=utf-8');

// Refresh forcé : invalider l'entrée cache avant de relancer ffprobe
if (isset($_GET['refresh']) && $_GET['refresh'] === '1') {
    $db->prepare("DELETE FROM probe_cache WHERE path = :p")->execute([':p' => $resolvedPath]);
    stream_log('PROBE refresh | ' . basename($resolvedPath));
}

// Cache SQLite : évite de relancer ffprobe si le fichier n'a pas changé
$mtime = filemtime($resolvedPath);
$cached = $db->prepare("SELECT result FROM probe_cache WHERE path = :p AND mtime = :m");
$cached->execute([':p' => $resolvedPath, ':m' => $mtime]);
if ($row = $cached->fetch()) {
    // Invalider les entrées cache sans isMP4/isMKV ni les champs du remux (pixFmt, videoDelay...) : ajoutés après coup
    // colorTransfer est optionnel (sera vide '' pour les anciens caches, pas grave)
    $decoded = json_decode($row['result'], true);
    // Mode on/optin and an H.264 entry written without the start lookup (mode was off, or it failed), or before the current
    // revision of the remux fields (undeclared-reordering repair): ask again.
    $startMissing = is_array($decoded) && probe_entry_is_stale($decoded, remux_mode());
    if (!$startMissing && isset($decoded['isMP4']) && isset($decoded['isMKV']) && isset($decoded['pixFmt']) && array_key_exists('videoDelay', $decoded) && array_key_exists('videoStart', $decoded)) {
        stream_log('PROBE cache-hit | ' . basename($resolvedPath) . ' | codec=' . ($decoded['videoCodec'] ?? '?') . ' h=' . ($decoded['videoHeight'] ?? '?') . ' audio=' . count($decoded['audio'] ?? []) . ' subs=' . count($decoded['subtitles'] ?? []));
        // A probe cached before the codec check may call 'text' a track ffmpeg cannot convert: classify it again
        $subsNow = subtitle_probe_reclassify($decoded['subtitles'] ?? []);
        if ($subsNow !== ($decoded['subtitles'] ?? [])) { $decoded['subtitles'] = $subsNow; $row['result'] = json_encode($decoded); }
        echo $row['result'];
        // The cached probe may predate the pre-cache (or it was cleaned): fetch the missing text tracks in the background
        if (($_GET['noprecache'] ?? '') !== '1') subtitle_precache_spawn($db, $resolvedPath, (int)$mtime, $subsNow);
        exit;
    }
}

$probeFp = acquireProbeSlot();
if (!$probeFp) {
    stream_log('PROBE 429 | ' . basename($resolvedPath) . ' | all probe slots busy');
    http_response_code(429);
    echo json_encode(['error' => 'too_many_probes']);
    exit;
}

$cmd = 'timeout ' . PROBE_TIMEOUT . ' ffprobe -v error' . ffmpeg_input_guard() . ' -show_entries format=duration,format_name,start_time,bit_rate -show_entries stream=index,codec_type,codec_name,profile,pix_fmt,start_time,width,height,color_transfer,color_primaries,color_space:stream_tags=language,title -of json '
    . escapeshellarg($resolvedPath) . ' 2>/dev/null';
try {
$output = shell_exec($cmd);
if ($output === null) {
    stream_log('PROBE failed (null output) | ' . basename($resolvedPath));
    http_response_code(500);
    echo json_encode(['error' => 'probe_failed']);
    exit;
}
$data = json_decode($output, true);
$duration = (float)($data['format']['duration'] ?? 0);
$formatName = $data['format']['format_name'] ?? '';
$isMP4 = str_contains($formatName, 'mp4') || str_contains($formatName, 'mov');
$isMKV = str_contains($formatName, 'matroska') || str_contains($formatName, 'webm');
$startTime = (float)($data['format']['start_time'] ?? 0);
$bitrateKbps = (int)round((float)($data['format']['bit_rate'] ?? 0) / 1000);
$audio = [];
$subs = [];
$audioIdx = 0;
$subIdx = 0;
$videoHeight = 0;
$videoCodec = '';
$colorTransfer = '';
$pixFmt = '';
$videoProfile = '';
$videoStart = null;
foreach (($data['streams'] ?? []) as $s) {
    $lang  = $s['tags']['language'] ?? '';
    $title = strip_tags($s['tags']['title'] ?? '');
    if ($s['codec_type'] === 'video' && !$videoHeight && isset($s['height'])
        && !in_array($s['codec_name'] ?? '', ['mjpeg', 'png', 'bmp'])) {
        $videoHeight = (int)$s['height'];
        $videoCodec = $s['codec_name'] ?? '';
        $colorTransfer = $s['color_transfer'] ?? '';
        $pixFmt = $s['pix_fmt'] ?? '';
        $videoProfile = $s['profile'] ?? '';
        $videoStart = is_numeric($s['start_time'] ?? null) ? (float)$s['start_time'] : null;
    } elseif ($s['codec_type'] === 'audio') {
        $label = $lang ? strtoupper($lang) : 'Piste ' . ($audioIdx + 1);
        if ($title) $label .= ' — ' . $title;
        $audio[] = ['index' => $audioIdx, 'stream' => $s['index'], 'codec' => $s['codec_name'], 'lang' => $lang, 'label' => $label, 'start' => is_numeric($s['start_time'] ?? null) ? (float)$s['start_time'] : null];
        $audioIdx++;
    } elseif ($s['codec_type'] === 'subtitle') {
        $imageCodecs = ['hdmv_pgs_subtitle', 'dvd_subtitle', 'dvb_subtitle', 'dvb_teletext', 'xsub', 'eia_608', 'eia_708'];
        // text only for codecs ffmpeg converts to WebVTT; an unknown codec (null) is neither burnt nor extracted
        $subType = in_array($s['codec_name'] ?? '', $imageCodecs) ? 'image' : (subtitle_text_codec($s['codec_name'] ?? null) ? 'text' : 'unknown');
        $label = $lang ? strtoupper($lang) : 'Sous-titre ' . ($subIdx + 1);
        if ($title) $label .= ' — ' . $title;
        if ($subType === 'image') $label .= ' ★'; // indique burn-in requis
        if ($subType === 'unknown') $label .= ' (non pris en charge)';
        $subs[] = ['index' => $subIdx, 'stream' => $s['index'], 'codec' => $s['codec_name'] ?? null, 'lang' => $lang, 'label' => $label, 'type' => $subType];
        $subIdx++;
    }
}
// Time between the first frame's pts and its dts: the player's S.offset at stream start is -videoDelay (remux).
// Only worth a second ffprobe for what the remux can carry (H.264); null = unknown (the player then does not remux).
$videoDelay = null;
$videoOffset0 = null;
$reorder = null;
$dtsShift = null;
$startLookup = null;
$startLookupFailed = false;
// Mode off: the remux is not offered, so no extra ffprobe under the probe slot (the cache is completed when the mode is switched on).
$remuxOn = remux_mode() !== 'off';
if ($videoCodec === 'h264' && $remuxOn) {
    $lookup = remux_start_lookup($resolvedPath, 0.0);
    $startInfo = $lookup['info'];
    $startLookupFailed = $startInfo === null && $lookup['failed'];
    if ($startInfo === null && !$lookup['failed']) $startLookup = $lookup['refused'] !== null ? 'refused' : 'none'; // ffprobe answered: no usable keyframe (AVI...) or an undeclared reordering that cannot be repaired, permanent
    if ($startInfo !== null) { $videoDelay = $startInfo['delay']; $videoOffset0 = $startInfo['offsetPrev']; $reorder = $startInfo['reorder']; $dtsShift = $startInfo['dtsShift']; }
}
$result = json_encode(['audio' => $audio, 'subtitles' => $subs, 'duration' => $duration, 'videoHeight' => $videoHeight, 'videoCodec' => $videoCodec, 'colorTransfer' => $colorTransfer, 'isMP4' => $isMP4, 'isMKV' => $isMKV, 'pixFmt' => $pixFmt, 'profile' => $videoProfile, 'startTime' => $startTime, 'bitrate' => $bitrateKbps, 'videoDelay' => $videoDelay, 'videoOffset0' => $videoOffset0, 'videoStart' => $videoStart, 'startLookup' => $startLookup, 'reorder' => $reorder, 'dtsShift' => $dtsShift, 'remuxRev' => REMUX_PROBE_REV]);
stream_log('PROBE ffprobe | ' . basename($resolvedPath) . ' | codec=' . $videoCodec . ' h=' . $videoHeight . ' dur=' . round($duration) . 's fmt=' . $formatName . ' audio=' . count($audio) . ' subs=' . count($subs));

// Stocker en cache (best-effort : on ignore si la DB est encore verrouillée)
// A start lookup that failed (ffprobe hiccup, busy disk, budget spent) is not worth keeping until the file changes: ask again
// next time. An answer without keyframe is permanent: cached with startLookup=none so the file is not probed again at each opening.
if (!$startLookupFailed) try {
    $db->prepare("INSERT OR REPLACE INTO probe_cache (path, mtime, result) VALUES (:p, :m, :r)")
       ->execute([':p' => $resolvedPath, ':m' => $mtime, ':r' => $result]);
} catch (PDOException $e) { /* lock résiduel — le probe sera recalculé au prochain appel */ }
echo $result;
} finally {
    releaseProbeSlot($probeFp);
}

// Pré-cache de TOUTES les pistes de sous-titres texte absentes du cache, en un seul passage ffmpeg détaché
// (le fichier est lu une fois ; un verrou par fichier évite les doublons, subtitle.php l'attend au lieu de relire le fichier).
if (($_GET['noprecache'] ?? '') !== '1') subtitle_precache_spawn($db, $resolvedPath, (int)$mtime, $subs);

exit;
