<?php
/**
 * Téléchargement public — Gère les URLs /dl/{token}
 * Vérifie le token, l'expiration, le mot de passe, puis sert le contenu
 *
 * - Fichiers : servis via X-Accel-Redirect (nginx sendfile, zero-copy, supporte resume)
 * - Dossiers : listing navigable avec téléchargement individuel de chaque fichier
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/comic.php';
require_once __DIR__ . '/auth.php';  // is_admin() for gating TMDB write endpoints

/**
 * Écrit l'état du stream actif dans /tmp/sharebox_stream_{md5(session_id())}.json
 * Préserve start_time si le fichier existe déjà, met à jour last_seen à chaque appel.
 */
function write_stream_info(array $info): void {
    if (PHP_SAPI === 'cli') return;
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $sid = session_id();
    if (empty($sid)) return;
    // On n'écrit pas dans $_SESSION — libère le verrou immédiatement.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $file = '/tmp/sharebox_stream_' . md5($sid) . '.json';
    $now = time();
    $is_new_stream = false;
    if (file_exists($file)) {
        $existing = @json_decode(@file_get_contents($file), true) ?: [];
        $info['start_time'] = $existing['start_time'] ?? (new DateTimeImmutable())->format('c');
    } else {
        $info['start_time'] = (new DateTimeImmutable())->format('c');
        $is_new_stream = true;
    }
    $info['last_seen'] = $now;
    @file_put_contents($file, json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    @chmod($file, 0600);

    // Log to activity_logs on first write only
    if ($is_new_stream) {
        try {
            require_once __DIR__ . '/db.php';
            require_once __DIR__ . '/functions.php';
            $db = get_db();
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $details = 'mode=' . $info['mode'] . ' | file=' . ($info['filename'] ?? '') . ' | user=' . ($info['user'] ?? 'anonymous');
            log_activity('stream_start', $info['user'] ?? null, $ip, $details);
        } catch (\Throwable $e) {
            // Non-fatal: logging failure must not break streaming
        }
    }
}

// Récupérer le token depuis l'URL (passé par nginx)
$token = $_GET['token'] ?? '';

if (empty($token) || !preg_match('/^[a-z0-9][a-z0-9-]{1,50}$/', $token)) {
    http_response_code(404);
    afficher_erreur('Lien introuvable', 'Ce lien de téléchargement n\'existe pas ou est invalide.');
    exit;
}

// Chercher le lien en base
$db = get_db();
$stmt = $db->prepare("SELECT * FROM links WHERE token = :token");
$stmt->execute([':token' => $token]);
$link = $stmt->fetch();
$stmt->closeCursor(); // an open read cursor makes the later share_attempt() write fail at once with "database is locked"

// Le jeton 'home' pointe sur BASE_PATH entier : il n'est servi que via browse.php,
// protege par Digest. Sinon ce point d'entree public exposait tous les homes.
// Le chemin ne suffit pas a le reconnaitre : la demo Docker partage BASE_PATH en public.
if ($link && $token === 'home' && !defined('SHAREBOX_BROWSE_ENTRY')) {
    stream_log('ACCESS 403 | token=' . $token . ' | lien interne hors browse.php');
    http_response_code(403);
    afficher_erreur('Accès interdit', 'Ce lien nécessite une authentification.');
    exit;
}

if (!$link) {
    stream_log('ACCESS 404 | token=' . $token . ' | not found');
    http_response_code(404);
    afficher_erreur('Lien introuvable', 'Ce lien n\'existe pas ou a été supprimé.');
    exit;
}

// Vérifier l'expiration
if ($link['expires_at'] !== null && strtotime($link['expires_at']) < time()) {
    stream_log('ACCESS 410 | token=' . $token . ' | expired ' . $link['expires_at']);
    http_response_code(410);
    afficher_erreur('Lien expiré', 'Ce lien de partage a expiré et n\'est plus disponible.');
    exit;
}

// A limited file link counts a stream as one download per session (count_stream_download()). The session is read first,
// so that a viewer already counted keeps the player, subtitles and streams after the link used up its limit.
$limitedFile = $link['max_downloads'] !== null && is_file($link['path']);
$streamRequest = in_array($_GET['stream'] ?? '', ['1', 'remux', 'transcode', 'hls'], true);
$sessionCountedStream = false;
if ($limitedFile && ($streamRequest || isset($_COOKIE[session_name()]))) {
    session_start();
    $sessionCountedStream = !empty($_SESSION['stream_counted_' . $token]);
}

// Vérifier la limite de téléchargements
// On a folder link only the ZIP is counted, so only the ZIP is refused: browsing and streaming stay open.
if ($link['max_downloads'] !== null && !$sessionCountedStream && ($limitedFile || ($_GET['zip'] ?? '') === '1') && (int)$link['download_count'] >= (int)$link['max_downloads']) {
    stream_log('ACCESS 410 | token=' . $token . ' | max_downloads reached (' . $link['download_count'] . '/' . $link['max_downloads'] . ')');
    http_response_code(410);
    afficher_erreur('Lien épuisé', 'Ce lien a atteint sa limite de téléchargements.');
    exit;
}

// Vérifier que le fichier/dossier existe toujours
if (!file_exists($link['path'])) {
    stream_log('ACCESS 404 | token=' . $token . ' | path gone: ' . $link['path']);
    http_response_code(404);
    afficher_erreur('Fichier introuvable', 'Le fichier ou dossier partagé n\'existe plus sur le serveur.');
    exit;
}

clearstatcache(true); // the realpath cache would keep the pre-swap target of a link root for minutes
if (!link_root_is_intact($link['path'], BASE_PATH, $link['created_by'] ?? null)) {
    stream_log('ACCESS 403 | token=' . $token . ' | link root is no longer under the library: ' . $link['path']);
    http_response_code(403);
    afficher_erreur('Accès interdit', 'Ce chemin n\'est pas autorisé.');
    exit;
}

// Gestion du mot de passe (via session pour ne pas redemander à chaque clic)
if ($link['password_hash'] !== null) {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $sessionKey = 'share_auth_' . $token;

    if (isset($_SESSION[$sessionKey]) && $_SESSION[$sessionKey] === true) {
        // Déjà authentifié
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        $ip = rate_limit_ip();
        $attempts = share_attempt($token, $ip);
        if ($attempts > AUTH_MAX_ATTEMPTS) {
            stream_log('AUTH brute-force | token=' . $token . ' | attempts=' . $attempts);
            http_response_code(429);
            afficher_formulaire_mdp($link['name'], 'Trop de tentatives. Réessayez plus tard.');
            exit;
        }
        if (!password_verify($_POST['password'], $link['password_hash'])) {
            stream_log('AUTH fail | token=' . $token . ' | attempt=' . $attempts);
            sleep(AUTH_FAIL_SLEEP);
            afficher_formulaire_mdp($link['name'], 'Mot de passe incorrect.');
            exit;
        }
        clear_share_attempts($token, $ip);
        $_SESSION[$sessionKey] = true;
        session_regenerate_id(true);
        stream_log('AUTH ok | token=' . $token);
    } else {
        afficher_formulaire_mdp($link['name']);
        exit;
    }
}

// Capturer les données session nécessaires avant de libérer le verrou.
// Sans session_write_close(), chaque requête HLS (~5s) bloque toutes les autres requêtes PHP.
$cachedSessionUser = (session_status() === PHP_SESSION_ACTIVE) ? ($_SESSION['sharebox_user'] ?? null) : null;
// HEAD and the player's slot check (transcode only) are not downloads. The session stays open until the count, which it serializes.
$streamCountsNow = $limitedFile && $streamRequest && !$sessionCountedStream && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD'
    && !(isset($_GET['slotcheck']) && $_GET['stream'] === 'transcode');
if (session_status() === PHP_SESSION_ACTIVE && !$streamCountsNow) session_write_close();

// Sous-chemin dans le dossier partagé (pour la navigation)
$subPath = $_GET['p'] ?? '';
// Fix double-encoding: only when %25 detected (literal '%' was double-encoded)
if (str_contains($subPath, '%25')) {
    $subPath = rawurldecode($subPath);
}
// is_path_within() accepts NVME_PATH: a '..' hop out of the share would land there.
if (preg_match('#(^|/)\.\.(/|$)#', $subPath) || str_contains($subPath, "\0")) { // realpath() throws on a NUL byte
    stream_log('ACCESS 403 | token=' . $token . ' | dot-dot segment: ' . $subPath);
    http_response_code(403);
    afficher_erreur('Accès interdit', 'Ce chemin n\'est pas autorisé.', lien_retour($token, $subPath, false));
    exit;
}

// Calculer le chemin réel demandé
$basePath = rtrim($link['path'], '/');
$targetPath = $subPath ? $basePath . '/' . $subPath : $basePath;
$resolvedPath = realpath($targetPath);

// Sécurité : le chemin résolu doit rester dans le dossier partagé
if (!is_path_within($resolvedPath, $basePath)) {
    stream_log('ACCESS 403 | token=' . $token . ' | path traversal: ' . ($subPath ?: '(root)'));
    http_response_code(403);
    afficher_erreur('Accès interdit', 'Ce chemin n\'est pas autorisé.', lien_retour($token, $subPath, false));
    exit;
}
if (is_sensitive_path($resolvedPath)) {
    stream_log('ACCESS 403 | token=' . $token . ' | sensitive path: ' . ($subPath ?: '(root)'));
    http_response_code(403);
    afficher_erreur('Accès interdit', 'Ce chemin n\'est pas autorisé.', lien_retour($token, '', false));
    exit;
}

// Liseuse et lecteur audio : fichiers en inline (liste blanche) et pages dédiées.
// A file link with a download limit stays a plain counted download: the reader's Range requests would get 410.
$readerAllowed = $subPath || $link['max_downloads'] === null;
if ($readerAllowed && ($_GET['inline'] ?? '') === '1' && is_file($resolvedPath)) {
    // Comics are served one page at a time: the archive itself never goes out inline.
    if (reader_kind($resolvedPath) === 'comic' && (($_GET['pages'] ?? '') === '1' || isset($_GET['page']))) {
        // HEAD never opens the archive: on a busy disk a probe must not cost a listing.
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
            if (isset($_GET['page'])) {
                if (comic_page_index($_GET['page'], PHP_INT_MAX) === null) http_response_code(404);
            } else {
                header('Content-Type: application/json');
            }
            exit;
        }
        $comicPages = comic_page_entries($resolvedPath);
        if ($comicPages === null) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'unreadable archive']);
            exit;
        }
        if (!isset($_GET['page'])) {
            header('Content-Type: application/json');
            echo json_encode(['pages' => count($comicPages)]);
            exit;
        }
        $comicIndex = comic_page_index($_GET['page'], count($comicPages));
        if ($comicIndex === null) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'no such page']);
            exit;
        }
        // Drop output buffers (zlib included): an image must not be gzipped.
        while (ob_get_level()) ob_end_clean();
        if (!comic_send_page($resolvedPath, $comicPages[$comicIndex])) {
            stream_log('READER comic 422 | ' . basename($resolvedPath) . ' | page=' . ($comicIndex + 1));
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'unreadable page']);
        }
        exit;
    }
    $inlineMime = inline_mime($resolvedPath);
    if ($inlineMime === null) {
        http_response_code(404);
        afficher_erreur('Introuvable', 'Ce fichier ne peut pas être affiché ici.', lien_retour($token, $subPath, true));
        exit;
    }
    // A compressing proxy drops Content-Length, and pdf.js then fetches the whole file.
    // The session's no-cache headers would make the browser fetch the whole book again on each open.
    header_remove('Pragma');
    header_remove('Expires');
    header('Cache-Control: private, max-age=86400, no-transform');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int)filemtime($resolvedPath)) . ' GMT');
    header('X-Content-Type-Options: nosniff');
    serve_file($resolvedPath, $inlineMime, 'inline; filename="' . addcslashes(preg_replace('/[\r\n\0]/', '', basename($resolvedPath)), '"\\') . '"');
}
$mediaPage = match (true) {
    is_dir($resolvedPath) && ($_GET['read'] ?? '') === '1' => 'reader_page',
    is_dir($resolvedPath) && ($_GET['listen'] ?? '') === '1' => 'audiobook_page',
    // The play link of a book row opens the reader on that book.
    $readerAllowed && is_file($resolvedPath) && ($_GET['play'] ?? '') === '1' && book_readable($resolvedPath) => 'reader_page',
    default => null,
};
if ($mediaPage !== null) {
    require __DIR__ . '/views/' . $mediaPage . '.php';
    exit;
}

// Si c'est un fichier
if (is_file($resolvedPath)) {
    // Mode lecture : page avec player video/audio
    if (isset($_GET['play']) && $_GET['play'] === '1') {
        $mediaType = get_media_type(basename($resolvedPath));
        if ($mediaType) {
            stream_log('PLAYER open | ' . $mediaType . ' | ' . basename($resolvedPath) . ($subPath ? ' | p=' . $subPath : ''));
            afficher_player($token, $link['name'], $subPath, $mediaType, $basePath);
            exit;
        }
    }

    // ffmpeg and ffprobe open whatever a playlist or a concat file names: only plain media goes in.
    if ((isset($_GET['probe']) || isset($_GET['subtitle']) || isset($_GET['keyframe']) || isset($_GET['keyframe_thumb']) || isset($_GET['precache_stop']))
        && get_stream_mime(strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION))) === null) {
        http_response_code(404);
        exit;
    }

    // Probe : retourne les pistes audio/sous-titres en JSON (pour le player)
    if (isset($_GET['probe']) && $_GET['probe'] === '1') {
        require __DIR__ . '/handlers/probe.php';
    }

    // Clic sur Télécharger dans le lecteur : l'extraction des sous-titres en arrière-plan ne sert plus à rien
    if (isset($_GET['precache_stop'])) {
        if (subtitle_precache_cancel(subtitle_precache_lock_path($resolvedPath))) stream_log('SUBTITLE bg-precache stopped (download) | ' . basename($resolvedPath));
        http_response_code(204);
        exit;
    }

    // Extraction sous-titre en WebVTT (avec cache SQLite)
    if (isset($_GET['subtitle'])) {
        require __DIR__ . '/handlers/subtitle.php';
    }

    // Keyframe lookup (remux) : image clé où démarre un flux remux demandé à T, avant que le lecteur le lance
    if (isset($_GET['keyframe'])) {
        require __DIR__ . '/handlers/keyframe.php';
    }

    // Thumbnail pour preview seekbar : frame JPEG 160×90 à un instant donné
    if (isset($_GET['keyframe_thumb'])) {
        $t = max(0, min(86400, (float)$_GET['keyframe_thumb']));
        if (!$resolvedPath || !file_exists($resolvedPath)) { http_response_code(204); exit; }
        $thumbSlot = acquireThumbSlot();
        if (!$thumbSlot) { http_response_code(204); exit; }
        $cmd = 'timeout 8 ffmpeg -hide_banner -loglevel error' . ffmpeg_input_guard() . ' -ss ' . escapeshellarg(sprintf('%.3f', $t))
             . ' -i ' . escapeshellarg($resolvedPath)
             . ' -vframes 1 -vf ' . escapeshellarg('scale=160:90:force_original_aspect_ratio=decrease,pad=160:90:(ow-iw)/2:(oh-ih)/2')
             . ' -q:v 8 -f image2pipe -vcodec mjpeg pipe:1';
        $desc = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $desc, $pipes);
        if (!$proc) { releaseProbeSlot($thumbSlot); http_response_code(204); exit; }
        $jpeg = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]); // évite le blocage pipe stderr sous charge
        fclose($pipes[1]); fclose($pipes[2]);
        $ret = proc_close($proc);
        releaseProbeSlot($thumbSlot);
        if ($ret !== 0 || !$jpeg) { http_response_code(204); exit; }
        header('Content-Type: image/jpeg');
        header('Cache-Control: max-age=300');
        echo $jpeg;
        exit;
    }

    if ($streamCountsNow) count_stream_download($db, $link, $token);

    // Mode streaming natif : sert le fichier brut (audio uniquement, ou fallback)
    if (isset($_GET['stream']) && $_GET['stream'] === '1') {
        write_stream_info([
            'user'         => $cachedSessionUser ?? 'anonymous',
            'filename'     => basename($resolvedPath),
            'path'         => $resolvedPath,
            'token'        => $token,
            'mode'         => 'native',
            'hls_pid_file' => null,
        ]);
        require __DIR__ . '/handlers/stream_native.php';
    }

    // Sélection de piste audio (paramètre &audio=N, index relatif dans les pistes audio)
    $audioTrack = isset($_GET['audio']) ? max(0, (int)$_GET['audio']) : 0;
    $audioMap = ' -map 0:v:0 -map 0:a:' . $audioTrack;

    // Seek coarse-only (keyframe seek avant -i). Imprécision max : ~2s sur x265 UHD.
    $startSec = isset($_GET['start']) && is_finite((float)$_GET['start']) ? min(86400.0, max(0.0, (float)$_GET['start'])) : 0;
    $seekArgBefore = $startSec > 0 ? ' -ss ' . escapeshellarg(sprintf('%.3f', $startSec)) : '';

    // Mode remux : repackage MKV→MP4 sans ré-encoder la vidéo (quasi zéro CPU)
    // Audio transcodé en AAC pour compatibilité (AC3/DTS → AAC, léger)
    if (isset($_GET['stream']) && $_GET['stream'] === 'remux') {
        // The player filters too, but the server is the authority: a direct URL must not wake up a disabled mode.
        if (remux_mode() === 'off') {
            stream_log('REMUX refused (mode off) | ' . basename($resolvedPath));
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'remux_disabled']);
            exit;
        }
        write_stream_info([
            'user'         => $cachedSessionUser ?? 'anonymous',
            'filename'     => basename($resolvedPath),
            'path'         => $resolvedPath,
            'token'        => $token,
            'mode'         => 'remux',
            'hls_pid_file' => null,
        ]);
        require __DIR__ . '/handlers/stream_remux.php';
    }

    // Mode transcodage complet : ré-encode vidéo + audio (CPU intensif)
    if (isset($_GET['stream']) && $_GET['stream'] === 'transcode') {
        write_stream_info([
            'user'         => $cachedSessionUser ?? 'anonymous',
            'filename'     => basename($resolvedPath),
            'path'         => $resolvedPath,
            'token'        => $token,
            'mode'         => 'transcode',
            'hls_pid_file' => null,
        ]);
        require __DIR__ . '/handlers/stream_transcode.php';
    }

    // Mode HLS : transcodage en segments TS pour iOS Safari
    // Safari refuse le streaming fMP4 progressif (broken pipe) — HLS est le seul format
    // que Safari iOS supporte nativement pour le streaming adaptatif.
    if (isset($_GET['stream']) && $_GET['stream'] === 'hls') {
        $hlsQuality  = validateQuality(isset($_GET['quality']) ? (int)$_GET['quality'] : 720);
        $hlsBurnSub  = validateBurnSub(isset($_GET['burnSub']) ? (int)$_GET['burnSub'] : -1, getSubtitleCount($db, $resolvedPath));
        $hlsFilterMode = validateFilterMode(isset($_GET['filter']) ? $_GET['filter'] : 'none');
        if ($hlsFilterMode === 'none' && isHDRFile($db, $resolvedPath)) $hlsFilterMode = 'hdr';
        $hlsKey      = md5($resolvedPath . '|' . filemtime($resolvedPath) . '|' . $hlsQuality . '|' . $audioTrack . '|' . $hlsBurnSub . '|' . $startSec . '|' . $hlsFilterMode);
        $hlsBaseDir  = (defined('STREAM_LOG') && STREAM_LOG ? dirname(STREAM_LOG) : sys_get_temp_dir()) . '/hls_cache';
        $hlsPidFile  = $hlsBaseDir . '/hls_' . $hlsKey . '/ffmpeg.pid';
        write_stream_info([
            'user'         => $cachedSessionUser ?? 'anonymous',
            'filename'     => basename($resolvedPath),
            'path'         => $resolvedPath,
            'token'        => $token,
            'mode'         => 'hls',
            'hls_pid_file' => $hlsPidFile,
        ]);
        require __DIR__ . '/handlers/stream_hls.php';
    }

    // Téléchargement direct
    stream_log('DOWNLOAD | ' . basename($resolvedPath) . ' | size=' . format_taille(filesize($resolvedPath)));
    if (!$subPath) {
        $updated = $db->prepare("UPDATE links SET download_count = download_count + 1 WHERE id = :id AND (max_downloads IS NULL OR max_downloads = 0 OR download_count < max_downloads)");
        $updated->execute([':id' => $link['id']]);
        if ($updated->rowCount() === 0 && (int)($link['max_downloads'] ?? 0) > 0) {
            stream_log('ACCESS 410 | token=' . $token . ' | max_downloads reached (atomic)');
            http_response_code(410);
            afficher_erreur('Lien épuisé', 'Ce lien a atteint sa limite de téléchargements.');
            exit;
        }
        $db->prepare("INSERT INTO download_logs (link_id, ip) VALUES (?, ?)")
           ->execute([(int)$link['id'], $_SERVER['REMOTE_ADDR'] ?? '']);
        $purgeFlag = sys_get_temp_dir() . '/sharebox_purge_dllogs';
        if (!file_exists($purgeFlag) || (time() - filemtime($purgeFlag)) > 3600) {
            $db->exec("DELETE FROM download_logs WHERE downloaded_at < datetime('now', '-30 days')");
            @touch($purgeFlag);
        }
    }

    $fileName = basename($resolvedPath);
    $safeFileName = preg_replace('/[\r\n\0]/', '', $fileName);
    serve_file(
        $resolvedPath,
        'application/octet-stream',
        'attachment; filename="' . addcslashes($safeFileName, '"\\') . '"'
    );
}

// Si c'est un dossier
if (is_dir($resolvedPath)) {
    stream_log('BROWSE | token=' . $token . ' | ' . ($subPath ?: '(root)') . ' | ' . basename($resolvedPath));

    // TMDB poster endpoints (search, batch, set)
    if (isset($_GET['posters']) || isset($_GET['tmdb_search']) || isset($_GET['tmdb_set']) || isset($_GET['folder_type_set']) || isset($_GET['ai_recheck']) || isset($_GET['tmdb_reload']) || isset($_GET['web_search']) || isset($_GET['web_poster_save'])) {
        // ?posters is the public grid display. Every other endpoint mutates
        // shared poster/type state or hits an external API (SSRF surface), so
        // it must be admin-only — a public /dl/{token} holder cannot write.
        $readOnlyPosters = isset($_GET['posters'])
            && !isset($_GET['tmdb_search']) && !isset($_GET['tmdb_set'])
            && !isset($_GET['folder_type_set']) && !isset($_GET['ai_recheck'])
            && !isset($_GET['tmdb_reload']) && !isset($_GET['web_search'])
            && !isset($_GET['web_poster_save']);
        // Session only: /dl/ has no HTTP auth in front, so a trusted header here is client-chosen (browse.php has).
        if (!$readOnlyPosters && !is_admin(defined('SHAREBOX_BROWSE_ENTRY'))) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'forbidden']);
            exit;
        }
        // A cross-site request cannot add a custom header without a preflight, which nothing here answers.
        $isPosterWrite = isset($_GET['tmdb_set']) || isset($_GET['folder_type_set']) || isset($_GET['ai_recheck'])
            || isset($_GET['tmdb_reload']) || isset($_GET['web_poster_save']);
        if ($isPosterWrite && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'sharebox') {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'forbidden']);
            exit;
        }
        require __DIR__ . '/handlers/tmdb.php';
    }

    // Mode ZIP : télécharger tout le dossier en un seul fichier
    if (isset($_GET['zip']) && $_GET['zip'] === '1') {
        $safeZipName = preg_replace('/[\r\n\0]/', '', basename($resolvedPath) . '.zip');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . addcslashes($safeZipName, '"\\') . '"');
            exit;
        }
        stream_log('ZIP start | ' . basename($resolvedPath));
        // Before the walk: the walk is the costly part, anonymous holders of a link must not run it in parallel without bound.
        [$zipSlot, $zipQueued] = acquireStreamSlot();
        register_shutdown_function(function () use (&$zipSlot) { releaseStreamSlot($zipSlot); });
        $maxZipSize = defined('MAX_ZIP_SIZE') ? MAX_ZIP_SIZE : 10 * 1024 * 1024 * 1024;
        $maxZipFiles = defined('MAX_ZIP_FILES') ? MAX_ZIP_FILES : 50000;
        [$zipFiles, $zipTotalSize] = zip_file_list($resolvedPath, $basePath, $maxZipFiles, $maxZipSize);
        if (!$zipFiles) {
            http_response_code(404);
            afficher_erreur('Dossier vide', 'Ce dossier ne contient aucun fichier à télécharger.', lien_retour($token, $subPath, false));
            exit;
        }
        if ($zipTotalSize > $maxZipSize || count($zipFiles) > $maxZipFiles) {
            http_response_code(413);
            afficher_erreur('Trop volumineux', 'Ce dossier dépasse la limite autorisée pour le téléchargement ZIP.');
            exit;
        }

        $parentDir = dirname($resolvedPath);
        $zipList = tempnam(sys_get_temp_dir(), 'sb_zip_');
        file_put_contents($zipList, implode("\n", $zipFiles) . "\n");
        register_shutdown_function(function () use ($zipList) { @unlink($zipList); });

        // Counted once the ZIP is known to be servable, so a refused or empty one does not use a download.
        if ($link['max_downloads'] !== null) count_stream_download($db, $link, $token);

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . addcslashes($safeZipName, '"\\') . '"');
        header('X-Accel-Buffering: no');

        // The timeout keeps a huge/slow tree from holding the slot forever.
        $zipTimeout = defined('ZIP_TIMEOUT') ? (int)ZIP_TIMEOUT : 3600;
        // The list goes on stdin: a name starting with '-' is a file there, not an option.
        $zipCmd = 'cd ' . escapeshellarg($parentDir) . ' && zip -0 - -@ < ' . escapeshellarg($zipList);
        passthru('timeout ' . $zipTimeout . ' sh -c ' . escapeshellarg($zipCmd));
        exit;
    }

    if (isset($_GET['q']) && trim($_GET['q']) !== '') {
        afficher_search_results($basePath, $token, $link['name'], trim($_GET['q']), $subPath);
        exit;
    }

    afficher_listing($resolvedPath, $basePath, $token, $link['name'], $subPath);
    exit;
}

http_response_code(404);
afficher_erreur('Introuvable', 'Ce fichier n\'existe pas.', lien_retour($token, $subPath, true));
exit;

// ============================================================================
// FONCTIONS
// ============================================================================

/**
 * Counts the session's first stream of a limited file link as one download, atomically: when the
 * limit is already used up the stream is refused. Closes the session, which carries the mark.
 */
function count_stream_download(PDO $db, array $link, string $token): void {
    $updated = $db->prepare("UPDATE links SET download_count = download_count + 1 WHERE id = :id AND download_count < max_downloads");
    $updated->execute([':id' => $link['id']]);
    if ($updated->rowCount() === 0) {
        stream_log('ACCESS 410 | token=' . $token . ' | max_downloads reached (stream)');
        http_response_code(410);
        afficher_erreur('Lien épuisé', 'Ce lien a atteint sa limite de téléchargements.');
        exit;
    }
    $_SESSION['stream_counted_' . $token] = true;
    session_write_close();
    $db->prepare("INSERT INTO download_logs (link_id, ip) VALUES (?, ?)")
       ->execute([(int)$link['id'], $_SERVER['REMOTE_ADDR'] ?? '']);
}

/**
 * Retourne le CSS commun pour toutes les pages publiques
 */
function css_public(): string {
    return <<<'CSS'
@import url('https://fonts.googleapis.com/css2?family=DM+Sans:opsz,wght@9..40,400;9..40,500;9..40,600;9..40,700&family=JetBrains+Mono:wght@400&display=swap');
:root {
    --bg-deep: #0c0e14;
    --bg-surface: #1a1d28;
    --bg-elevated: #222530;
    --bg-hover: #282b38;
    --accent: #f0a030;
    --accent-soft: rgba(240,160,48,.12);
    --text-primary: #e8eaf0;
    --text-secondary: #8b90a0;
    --text-muted: #555968;
    --border: rgba(255,255,255,.06);
    --red: #ef5350;
    --green: #66bb6a;
    --blue: #42a5f5;
    --radius-sm: 6px;
    --radius-md: 10px;
    --radius-lg: 16px;
    --font-sans: 'DM Sans', -apple-system, BlinkMacSystemFont, sans-serif;
    --font-mono: 'JetBrains Mono', monospace;
}
* { box-sizing: border-box; margin: 0; padding: 0; }
body {
    font-family: var(--font-sans);
    background: var(--bg-deep);
    color: var(--text-primary);
    min-height: 100vh;
    -webkit-font-smoothing: antialiased;
}
body::before {
    content: '';
    position: fixed;
    inset: 0;
    background:
        radial-gradient(ellipse 80% 50% at 50% -20%, rgba(240,160,48,.03), transparent),
        linear-gradient(rgba(255,255,255,.015) 1px, transparent 1px),
        linear-gradient(90deg, rgba(255,255,255,.015) 1px, transparent 1px);
    background-size: 100% 100%, 48px 48px, 48px 48px;
    pointer-events: none;
    z-index: 0;
}
CSS;
}

/**
 * Affiche le listing d'un dossier partagé
 */
function afficher_listing(string $dirPath, string $basePath, string $token, string $shareName, string $subPath): void {
    $items = scandir($dirPath);
    $folders = [];
    $files = [];

    $hiddenDirs = defined('HIDDEN_DIRS') ? HIDDEN_DIRS : [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item[0] === '.') continue;
        if (in_array($item, $hiddenDirs, true)) continue;
        $fullItem = $dirPath . '/' . $item;
        if (is_sensitive_path($fullItem)) continue; // .torrent files: a listed entry would answer 403
        if (is_dir($fullItem)) {
            $folders[] = ['name' => $item, 'has_video' => dir_has_video($fullItem)];
        } elseif (!str_ends_with($item, '.meta')) { // rtorrent leftovers
            $files[] = ['name' => $item, 'size' => filesize($fullItem)];
        }
    }

    usort($folders, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    usort($files, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));

    $baseUrl = '/dl/' . htmlspecialchars($token);
    $shareNameHtml = htmlspecialchars($shareName);
    $backLinkHtml = back_link_html();
    $folderName = $subPath !== '' ? basename($subPath) : $shareName;
    $folderNameHtml = htmlspecialchars($folderName);
    $backLinkHtml = back_link_html();
    $pageTitleHtml = $subPath !== '' ? $folderNameHtml . ' — ' . $shareNameHtml : $shareNameHtml;
    $css = css_public();
    $hasFolders = count($folders) > 0;

    // Check if this folder is tagged as "movies"
    $db = get_db();
    $currentFolderType = 'series';
    $stmtType = $db->prepare("SELECT folder_type FROM folder_posters WHERE path = :p");
    $stmtType->execute([':p' => $dirPath]);
    $typeRow = $stmtType->fetch();
    if ($typeRow && $typeRow['folder_type']) {
        $currentFolderType = $typeRow['folder_type'];
    }
    $isMoviesFolder = ($currentFolderType === 'movies');
    $videoFiles = [];
    if ($isMoviesFolder) {
        foreach ($files as $f) {
            if (get_media_type($f['name']) === 'video') {
                $videoFiles[] = $f;
            }
        }
    }
    $hasGridItems = $hasFolders || !empty($videoFiles);

    // Breadcrumb
    $breadcrumb = '<a href="' . $baseUrl . '">' . $shareNameHtml . '</a>';
    if ($subPath) {
        $parts = explode('/', $subPath);
        $cumul = '';
        foreach ($parts as $i => $part) {
            $cumul .= ($cumul ? '/' : '') . $part;
            $partHtml = htmlspecialchars($part);
            if ($i < count($parts) - 1) {
                $breadcrumb .= '<span class="sep">/</span><a href="' . $baseUrl . '?p=' . rawurlencode($cumul) . '">' . $partHtml . '</a>';
            } else {
                $breadcrumb .= '<span class="sep">/</span><span class="current">' . $partHtml . '</span>';
            }
        }
    }

    // Palette de couleurs pour les placeholders grille (dérivées du thème)
    $cardColors = ['#c06020','#2a7a5a','#4a5a8a','#8a4a6a','#5a7a3a','#7a5a2a','#3a6a7a','#6a3a5a'];

    echo <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0c0e14">
    <link rel="manifest" href="/share/manifest.json">
    <link rel="icon" type="image/svg+xml" href="/share/favicon.svg">
    <title>{$pageTitleHtml}</title>
    <style>{$css}
@keyframes fadeUp { from{opacity:0;transform:translateY(6px)} to{opacity:1;transform:none} }
@keyframes fadeScale { from{opacity:0;transform:scale(.92)} to{opacity:1;transform:none} }
.page { position:relative; z-index:1; max-width:1100px; margin:0 auto; padding:2rem 1.25rem 4rem; }
.header { display:flex; align-items:center; gap:.7rem; margin-bottom:1rem; padding-bottom:1rem; border-bottom:1px solid var(--border); }
.header-icon { width:36px; height:36px; background:var(--accent-soft); border-radius:var(--radius-md); display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.header-title { font-size:1.1rem; font-weight:700; color:#fff; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.header-back { margin-left:auto; flex-shrink:0; color:var(--text-secondary); font-size:.8rem; text-decoration:none; padding:.3rem .6rem; border:1px solid var(--border); border-radius:var(--radius-sm); }
.header-back:hover { color:var(--accent); border-color:var(--accent); }
.breadcrumb { display:flex; align-items:center; gap:.1rem; margin-bottom:1.1rem; font-size:.82rem; overflow-x:auto; white-space:nowrap; -webkit-overflow-scrolling:touch; scrollbar-width:none; padding:.3rem 0; }
.breadcrumb::-webkit-scrollbar { display:none; }
.breadcrumb a { color:var(--accent); text-decoration:none; font-weight:500; flex-shrink:0; }
.breadcrumb a:hover { color:#ffc060; }
.breadcrumb .sep { color:var(--text-muted); margin:0 .2rem; flex-shrink:0; }
.breadcrumb .current { color:var(--text-secondary); font-weight:500; flex-shrink:0; }
.toolbar { display:flex; align-items:center; gap:.4rem; margin-bottom:.7rem; flex-wrap:wrap; }
.toolbar-info { color:var(--text-muted); font-size:.79rem; margin-right:auto; white-space:nowrap; }
.sort-bar { display:flex; align-items:center; gap:.25rem; }
.sort-btn,.tb-icon { display:inline-flex; align-items:center; gap:.2rem; padding:.28rem .55rem; border:1px solid var(--border); border-radius:var(--radius-sm); background:transparent; color:var(--text-muted); font-family:var(--font-sans); font-size:.73rem; font-weight:600; cursor:pointer; transition:all .15s; white-space:nowrap; }
.sort-btn:hover,.tb-icon:hover { color:var(--text-secondary); border-color:rgba(255,255,255,.12); }
.sort-btn.active,.tb-icon.active { color:var(--accent); border-color:rgba(240,160,48,.25); background:var(--accent-soft); }
.sort-btn svg { transition:transform .15s; }
.sort-btn.desc svg { transform:rotate(180deg); }
.search-box { padding:.3rem .65rem; border:1px solid var(--border); border-radius:var(--radius-sm); background:rgba(255,255,255,.03); color:var(--text-primary); font-family:var(--font-sans); font-size:.8rem; outline:none; transition:border-color .15s; width:175px; }
.search-box:focus { border-color:var(--accent); box-shadow:0 0 0 2px var(--accent-soft); }
.search-box::placeholder { color:var(--text-muted); }
.btn-search-go { display:inline-flex; align-items:center; gap:.3rem; padding:.28rem .65rem; border:none; border-radius:var(--radius-sm); background:var(--accent); color:var(--bg-deep); font-family:var(--font-sans); font-size:.78rem; font-weight:700; cursor:pointer; transition:background .15s; white-space:nowrap; }
.btn-search-go:hover { background:#ffc060; }
.btn-search-go.hidden { display:none; }
.grid-card-path { font-size:.68rem; color:rgba(255,255,255,.35); margin-top:.15rem; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.search-back { display:inline-flex; align-items:center; gap:.35rem; font-size:.82rem; color:var(--accent); text-decoration:none; margin-bottom:.8rem; }
.search-back:hover { color:#ffc060; }
.search-results-label { font-size:.8rem; color:var(--text-muted); margin-bottom:.7rem; }
.btn-zip { display:inline-flex; align-items:center; gap:.35rem; padding:.38rem .85rem; border:none; border-radius:var(--radius-sm); background:var(--accent); color:var(--bg-deep); font-family:var(--font-sans); font-size:.82rem; font-weight:700; cursor:pointer; text-decoration:none; transition:all .15s; white-space:nowrap; }
.btn-zip:hover { background:#ffc060; box-shadow:0 2px 12px rgba(240,160,48,.25); }
.btn-zip:active { transform:scale(.97); }
/* ── List view ── */
.panel { background:rgba(26,29,40,.65); border:1px solid rgba(255,255,255,.07); border-radius:var(--radius-lg); backdrop-filter:blur(12px); overflow:hidden; }
.row { display:flex; align-items:center; min-height:48px; padding:.5rem 1rem; border-bottom:1px solid var(--border); transition:background .12s; text-decoration:none; color:var(--text-primary); animation:fadeUp .22s ease both; }
.row:last-child { border-bottom:none; }
.row:hover { background:rgba(255,255,255,.022); }
.row:nth-child(1){animation-delay:.03s}.row:nth-child(2){animation-delay:.06s}.row:nth-child(3){animation-delay:.09s}.row:nth-child(4){animation-delay:.12s}.row:nth-child(5){animation-delay:.15s}.row:nth-child(6){animation-delay:.18s}.row:nth-child(7){animation-delay:.21s}.row:nth-child(8){animation-delay:.24s}.row:nth-child(n+9){animation-delay:.27s}
.row-icon { width:32px; height:32px; border-radius:8px; display:flex; align-items:center; justify-content:center; margin-right:.7rem; flex-shrink:0; }
.row-icon.folder { background:var(--accent-soft); }
.row-icon.up { background:rgba(255,255,255,.04); }
.row-icon.vid { background:rgba(102,187,106,.1); }
.row-icon.aud { background:rgba(171,71,188,.12); }
.row-icon.img { background:rgba(38,198,218,.1); }
.row-icon.arc { background:rgba(239,83,80,.1); }
.row-icon.book { background:rgba(121,134,203,.12); }
.row-icon.file { background:rgba(66,165,245,.08); }
.row-name { flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-size:.875rem; }
.row-name.is-folder { color:var(--accent); font-weight:500; }
.row-ext { color:var(--text-muted); font-size:.68rem; font-family:var(--font-mono); text-transform:uppercase; background:rgba(255,255,255,.04); padding:.1rem .35rem; border-radius:4px; flex-shrink:0; margin-left:.5rem; letter-spacing:.04em; }
.row-meta { color:var(--text-muted); font-size:.78rem; font-family:var(--font-mono); margin-left:auto; padding-left:.6rem; white-space:nowrap; flex-shrink:0; }
.btn-play { display:flex; align-items:center; justify-content:center; width:30px; height:30px; border-radius:50%; background:rgba(102,187,106,.12); color:var(--green); cursor:pointer; flex-shrink:0; margin-left:.5rem; transition:background .15s,transform .12s; border:1px solid rgba(102,187,106,.2); }
.btn-play-slot { width:30px; margin-left:.5rem; flex-shrink:0; }
.btn-play:hover { background:rgba(102,187,106,.22); border-color:rgba(102,187,106,.4); transform:scale(1.08); }
.btn-play:active { transform:scale(.92); }
.empty { text-align:center; padding:3rem 1rem; color:var(--text-muted); }
.empty-icon { font-size:2rem; display:block; margin-bottom:.6rem; opacity:.35; }
.row.hidden { display:none; }
/* ── Grid view ── */
.grid-wrap { display:grid; grid-template-columns:repeat(auto-fill,minmax(var(--card-size,180px),1fr)); gap:.75rem; margin-bottom:1rem; }
.grid-wrap.hidden { display:none; }
.grid-card { position:relative; border-radius:var(--radius-md); overflow:hidden; cursor:pointer; text-decoration:none; color:var(--text-primary); transition:transform .18s,box-shadow .18s; animation:fadeScale .25s ease both; border:1px solid rgba(255,255,255,.06); display:flex; flex-direction:column; contain:layout style; }
.grid-card:hover { transform:translateY(-4px) scale(1.02); box-shadow:0 12px 32px rgba(0,0,0,.5); border-color:rgba(240,160,48,.2); will-change:transform; }
.grid-card-bg { aspect-ratio:2/3; display:flex; align-items:center; justify-content:center; background-size:cover; background-position:center; transition:background-image .3s; }
.grid-card.has-poster .grid-card-letter { display:none; }
.grid-card.has-poster .grid-card-icon { display:none; }
.grid-card-overview { position:absolute; inset:0; background:rgba(6,8,14,.92); backdrop-filter:blur(8px); padding:.6rem; display:flex; flex-direction:column; justify-content:flex-end; opacity:0; transition:opacity .2s; pointer-events:none; }
.grid-card:hover .grid-card-overview, .grid-card.ov-open .grid-card-overview { opacity:1; }
.grid-card-overview-title { font-size:.85rem; font-weight:700; color:var(--accent); margin-bottom:.35rem; line-height:1.25; }
.grid-card-overview-text { font-size:.74rem; color:#ccc; line-height:1.5; display:-webkit-box; -webkit-line-clamp:8; -webkit-box-orient:vertical; overflow:hidden; }
.grid-card-confidence { position:absolute; bottom:.4rem; right:.4rem; width:7px; height:7px; border-radius:50%; opacity:.6; z-index:4; pointer-events:none; }
.grid-card-rating { position:absolute; top:.5rem; left:.5rem; background:rgba(0,0,0,.65); backdrop-filter:blur(4px); border-radius:4px; padding:.15rem .4rem; font-size:.7rem; font-weight:700; color:#f0c040; z-index:5; pointer-events:none; letter-spacing:.02em; line-height:1.4; }
.grid-card-watched { position:absolute; top:.42rem; right:1.8rem; width:18px; height:18px; border-radius:50%; background:rgba(61,220,132,.85); display:flex; align-items:center; justify-content:center; z-index:4; pointer-events:none; font-size:.75rem; color:#000; font-weight:700; }
.grid-card-overview-meta { font-size:.72rem; color:rgba(255,255,255,.5); margin-bottom:.28rem; }
.grid-card-ctx { position:absolute; top:.5rem; right:.5rem; width:26px; height:26px; border-radius:50%; background:rgba(0,0,0,.55); border:1px solid rgba(255,255,255,.15); display:flex; align-items:center; justify-content:center; cursor:pointer; opacity:0; transition:opacity .15s; z-index:5; color:rgba(255,255,255,.8); }
.grid-card:hover .grid-card-ctx, .grid-card.poster-broken .grid-card-ctx { opacity:1; }
@media(hover:none){ .grid-card-ctx { opacity:1; } }
.grid-card-ctx:hover { background:rgba(0,0,0,.8); border-color:var(--accent); color:var(--accent); }
.grid-card.menu-elevated { z-index:10; position:relative; }
.grid-card-menu { position:absolute; top:calc(.5rem + 30px); right:.5rem; background:#1a1a2e; border:1px solid rgba(255,255,255,.15); border-radius:8px; padding:.3rem 0; min-width:160px; z-index:20; box-shadow:0 4px 12px rgba(0,0,0,.5); display:none; max-height:calc(100vh - 4rem); overflow-y:auto; }
.grid-card-menu.flip-up { top:auto; bottom:calc(.5rem + 30px); }
.grid-card-menu.open { display:block; }
.grid-card-menu-item { display:flex; align-items:center; gap:.5rem; padding:.45rem .75rem; color:rgba(255,255,255,.85); font-size:.78rem; cursor:pointer; white-space:nowrap; transition:background .1s; }
.grid-card-menu-item:hover { background:rgba(255,255,255,.08); }
.grid-card-menu-item svg { width:14px; height:14px; flex-shrink:0; }
.grid-card-ai-pending { position:absolute; inset:0; background:rgba(0,0,0,.7); display:flex; flex-direction:column; align-items:center; justify-content:center; z-index:4; pointer-events:none; gap:.4rem; }
.grid-card-ai-pending svg { width:20px; height:20px; color:var(--accent); opacity:.8; animation:spin 2s linear infinite; }
.grid-card-ai-pending span { font-size:.65rem; color:rgba(255,255,255,.7); text-align:center; line-height:1.3; padding:0 .5rem; }
@keyframes spin { to { transform:rotate(360deg); } }
/* Shimmer during poster loading */
@keyframes shimmer { 0%{background-position:-200% 0} 100%{background-position:200% 0} }
.grid-card:not(.has-poster):not(.poster-resolved) .grid-card-bg { background-image:linear-gradient(110deg,rgba(255,255,255,.02) 30%,rgba(255,255,255,.06) 50%,rgba(255,255,255,.02) 70%); background-size:200% 100%; animation:shimmer 2s ease-in-out infinite; }
.grid-card.poster-broken .grid-card-bg::after { content:'\26A0'; position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); font-size:2rem; color:rgba(255,255,255,.25); pointer-events:none; }
/* Poster picker modal */
.poster-modal { position:fixed; inset:0; z-index:100; background:rgba(0,0,0,.7); display:flex; align-items:center; justify-content:center; backdrop-filter:blur(4px); animation:fadeUp .15s ease; }
.poster-modal-card { background:var(--bg-surface); border:1px solid rgba(255,255,255,.1); border-radius:var(--radius-lg); padding:1.5rem; max-width:720px; width:94%; max-height:85vh; overflow-y:auto; }
.poster-modal h3 { font-size:1rem; font-weight:700; margin-bottom:.6rem; color:var(--text-primary); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.poster-modal-grid { display:grid; grid-template-columns:repeat(3,1fr); gap:.8rem; }
.poster-modal-item { position:relative; aspect-ratio:2/3; border-radius:var(--radius-sm); overflow:hidden; cursor:pointer; border:2px solid transparent; transition:border-color .15s,transform .12s; }
.poster-modal-item:hover { border-color:var(--accent); transform:scale(1.03); }
.poster-modal-item img { width:100%; height:100%; object-fit:cover; }
.poster-modal-info { position:absolute; bottom:0; left:0; right:0; padding:.4rem .5rem; background:rgba(0,0,0,.72); backdrop-filter:blur(4px); text-align:center; font-size:.78rem; color:#fff; font-weight:700; line-height:1.3; text-shadow:0 1px 2px rgba(0,0,0,.5); overflow-wrap:break-word; word-break:break-word; text-wrap:balance; }
.poster-modal-close { margin-top:1rem; padding:.5rem .8rem; border:1px solid var(--border); border-radius:var(--radius-sm); background:transparent; color:var(--text-secondary); font-family:var(--font-sans); font-size:.82rem; cursor:pointer; width:100%; }
.poster-modal-close:hover { background:rgba(255,255,255,.05); color:var(--text-primary); }
.poster-modal-more { grid-column:1/-1; text-align:center; padding:.9rem; cursor:pointer; color:var(--accent); border:1px dashed rgba(240,160,48,.3); border-radius:var(--radius-sm); font-size:.82rem; font-weight:600; transition:background .15s; }
.poster-modal-more:hover { background:rgba(240,160,48,.08); }
.poster-modal-item.poster-portrait { border-color:rgba(76,175,80,.45); }
.poster-modal-item.poster-portrait::after { content:'2:3'; position:absolute; top:.3rem; right:.3rem; background:rgba(76,175,80,.85); color:#fff; font-size:.6rem; font-weight:700; padding:.1rem .35rem; border-radius:.2rem; line-height:1.3; }
.poster-modal-item.poster-loading img { filter:brightness(.4); }
.poster-modal-item.poster-loading::before { content:''; position:absolute; top:50%; left:50%; width:1.5rem; height:1.5rem; margin:-.75rem 0 0 -.75rem; border:2px solid rgba(255,255,255,.3); border-top-color:var(--accent); border-radius:50%; animation:spin .6s linear infinite; z-index:2; }
.grid-card-letter { font-family:var(--font-sans); font-weight:700; font-size:3rem; color:rgba(255,255,255,.18); text-transform:uppercase; user-select:none; }
.grid-card-icon { position:absolute; top:.7rem; right:.7rem; opacity:.25; }
.grid-card-label { padding:.4rem .5rem; background:rgba(0,0,0,.72); text-align:center; min-height:3rem; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.grid-card-title { font-size:.85rem; font-weight:700; line-height:1.3; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; text-shadow:0 1px 2px rgba(0,0,0,.5); overflow-wrap:break-word; word-break:break-word; hyphens:auto; text-wrap:balance; }
/* animation-delay set inline per card for smooth stagger beyond 7 items */
.grid-card.hidden { display:none; }
/* ── Settings dropdown ── */
.gear-wrap { position:relative; }
.gear-panel { display:none; position:absolute; top:calc(100% + 6px); right:0; z-index:50; min-width:260px; background:rgba(22,25,35,.96); border:1px solid rgba(255,255,255,.1); border-radius:var(--radius-md); backdrop-filter:blur(16px); box-shadow:0 16px 48px rgba(0,0,0,.6); padding:.5rem 0; animation:fadeUp .15s ease; }
.gear-panel.open { display:block; }
.gear-section { padding:.55rem .9rem; }
.gear-section + .gear-section { border-top:1px solid rgba(255,255,255,.05); }
.gear-label { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--text-muted); margin-bottom:.4rem; }
.gear-row { display:flex; align-items:center; gap:.4rem; margin-bottom:.3rem; }
.gear-row:last-child { margin-bottom:0; }
.gear-toggle { display:flex; gap:0; border:1px solid var(--border); border-radius:var(--radius-sm); overflow:hidden; }
.gear-opt { padding:.3rem .65rem; font-family:var(--font-sans); font-size:.75rem; font-weight:600; background:transparent; color:var(--text-muted); border:none; cursor:pointer; transition:all .12s; white-space:nowrap; }
.gear-opt:not(:last-child) { border-right:1px solid var(--border); }
.gear-opt:hover { color:var(--text-secondary); }
.gear-opt.active { background:var(--accent-soft); color:var(--accent); }
.gear-select { flex:1; padding:.28rem .5rem; border:1px solid var(--border); border-radius:var(--radius-sm); background:rgba(255,255,255,.04); color:var(--text-primary); font-family:var(--font-sans); font-size:.78rem; outline:none; cursor:pointer; -webkit-appearance:none; appearance:none; background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='10' fill='%238b90a0' viewBox='0 0 16 16'%3E%3Cpath d='M8 11L3 6h10z'/%3E%3C/svg%3E"); background-repeat:no-repeat; background-position:right .4rem center; padding-right:1.4rem; }
.gear-select:focus { border-color:var(--accent); }
.gear-select option { background:#1a1d28; color:#e8eaf0; }
@media(max-width:640px){.row-name{white-space:normal;word-break:break-word;font-size:.83rem}.row-ext{display:none}.search-box{width:115px}.row,.btn-media{min-height:44px}.grid-wrap{grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:.5rem}}
@media(max-width:480px){.page{padding:1.1rem .85rem 3rem}.row{padding:.45rem .75rem}.row-icon{width:28px;height:28px;margin-right:.55rem}.btn-zip{flex:1;justify-content:center}.search-wrap{order:-1;flex:1 1 100%}.search-box{flex:1;width:auto;min-width:80px;min-height:40px}.toolbar-info{display:none}.tb-icon,.tb-refresh{flex:none;width:40px;height:40px;padding:0;justify-content:center}.sort-btn,.btn-zip:not(.btn-media),.btn-search-go{min-height:40px}.sort-btn{padding:.28rem .8rem}.gear-panel{right:-1rem;min-width:240px}.grid-wrap{grid-template-columns:repeat(auto-fill,minmax(120px,1fr))}}
/* ── Continue Watching ── */
.cw-section{margin-bottom:1.5rem}
.cw-title{font-size:.75rem;font-weight:700;color:var(--text-muted);margin-bottom:.5rem;text-transform:uppercase;letter-spacing:.06em}
.cw-scroll{display:flex;gap:.75rem;flex-wrap:wrap}

.cw-card{flex:0 0 180px;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.08);border-radius:8px;padding:.75rem;text-decoration:none;color:inherit;transition:background .15s,border-color .15s;display:block}
.cw-card:hover{background:rgba(255,255,255,.08);border-color:rgba(240,160,48,.3)}
.cw-filename{font-size:.8rem;font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-bottom:.25rem}
.cw-meta{font-size:.7rem;color:var(--text-secondary);margin-bottom:.5rem}
.cw-bar{height:3px;background:rgba(255,255,255,.1);border-radius:2px;overflow:hidden}
.cw-progress{height:100%;background:var(--accent);border-radius:2px}
    </style>
</head>
<body>
<div class="page">
    <div class="header">
        <div class="header-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" style="color:var(--accent)"><path d="M2 6a2 2 0 012-2h5l2 2h9a2 2 0 012 2v10a2 2 0 01-2 2H4a2 2 0 01-2-2V6z"/></svg></div>
        <div class="header-title">{$folderNameHtml}</div>
        {$backLinkHtml}
    </div>
    <nav class="breadcrumb">{$breadcrumb}</nav>
HTML;

    // Compter le total des éléments et construire l'URL ZIP
    $totalItems = count($folders) + count($files);
    $totalFiles = count($files);
    if ($totalItems > 0) {
        $zipUrl = $baseUrl . '?zip=1';
        if ($subPath) {
            $zipUrl = $baseUrl . '?p=' . rawurlencode($subPath) . '&zip=1';
        }
        $itemsLabel = $totalItems . ' élément' . ($totalItems > 1 ? 's' : '');
        echo '<div class="toolbar">';
        echo '<span class="toolbar-info">' . $itemsLabel . '</span>';

        // Liseuse / lecteur audio : déduits des noms déjà listés, sans I/O de plus
        $listingActions = listing_actions(array_column($files, 'name'));
        if ($listingActions['toolbar'] !== null) {
            $mediaUrl = $baseUrl . '?' . ($subPath ? 'p=' . rawurlencode($subPath) . '&' : '') . $listingActions['toolbar']['param'] . '=1';
            echo '<a class="btn-zip btn-media" style="background:transparent;border:1px solid var(--accent);color:var(--accent)" href="' . htmlspecialchars($mediaUrl) . '">' . $listingActions['toolbar']['label'] . '</a>';
        }

        // Barre de tri (seulement si des fichiers à trier)
        if ($totalFiles > 1) {
            $arrow = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M12 5v14M5 12l7 7 7-7"/></svg>';
            echo '<div class="sort-bar">';
            echo '<button class="sort-btn active" data-sort="name" onclick="tri(this,\'name\')">' . $arrow . ' Nom</button>';
            echo '<button class="sort-btn" data-sort="size" onclick="tri(this,\'size\')">' . $arrow . ' Taille</button>';
            echo '</div>';
        }

        // Recherche (seulement si 10+ éléments)
        if ($totalItems >= 10) {
            $baseUrlJs = htmlspecialchars(json_encode($baseUrl), ENT_QUOTES);
            $subPathJs = htmlspecialchars(json_encode($subPath), ENT_QUOTES);
            echo '<div class="search-wrap" style="position:relative;display:inline-flex;align-items:center">';
            echo '<input class="search-box" id="main-search" type="text" placeholder="Rechercher..." '
               . 'oninput="filtrer(this.value);document.getElementById(\'search-go-btn\').classList.toggle(\'hidden\',!this.value.trim())" '
               . 'onkeydown="if(event.key===\'Enter\'&&this.value.trim()){event.preventDefault();lancerRechercheGlobale(BASE_URL,SUB_PATH)}">';
            echo '<button class="btn-search-go hidden" id="search-go-btn" onclick="lancerRechercheGlobale(BASE_URL,SUB_PATH)" '
               . 'title="Rechercher dans tous les sous-dossiers" style="margin-left:.3rem">'
               . '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>'
               . ' Tout</button>';
            echo '</div>';
        }

        // Toggle grille/liste (si dossiers présents)
        if ($hasGridItems) {
            echo '<button class="tb-icon" id="view-toggle" onclick="toggleView()" title="Basculer grille / liste">';
            echo '<svg id="view-icon-grid" width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>';
            echo '</button>';
        }

        // Settings gear
        echo '<div class="gear-wrap">';
        echo '<button class="tb-icon" id="gear-btn" onclick="toggleGear(event)" title="Préférences">';
        echo '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 01-2.83 2.83l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09A1.65 1.65 0 009 19.4a1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06A1.65 1.65 0 004.68 15a1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06A1.65 1.65 0 009 4.68a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06A1.65 1.65 0 0019.4 9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/></svg>';
        echo '</button>';
        echo '<div class="gear-panel" id="gear-panel">';
        // Comportement clic
        echo '<div class="gear-section"><div class="gear-label">Au clic sur une vidéo</div><div class="gear-row"><div class="gear-toggle" id="gt-click">';
        echo '<button class="gear-opt active" data-val="play" onclick="setPref(\'click\',\'play\',this)">Lire</button>';
        echo '<button class="gear-opt" data-val="download" onclick="setPref(\'click\',\'download\',this)">Télécharger</button>';
        echo '</div></div></div>';
        // Qualité par défaut
        echo '<div class="gear-section"><div class="gear-label">Qualité par défaut</div><div class="gear-row">';
        echo '<select class="gear-select" id="gs-quality" onchange="lsSet(\'pref_quality\',this.value)">';
        echo '<option value="480">480p</option><option value="720" selected>720p</option><option value="1080">1080p</option>';
        echo '</select></div></div>';
        // Filtres vidéo
        echo '<div class="gear-section"><div class="gear-label">Filtres vidéo</div><div class="gear-row">';
        echo '<select class="gear-select" id="gs-filter" onchange="lsSet(\'pref_filter\',this.value)">';
        echo '<option value="none" selected>Aucun</option>';
        echo '<option value="hdr">HDR→SDR</option>';
        echo '<option value="anime">Anime</option>';
        echo '<option value="smooth">Lissage</option>';
        echo '<option value="sharp">Netteté</option>';
        echo '</select></div></div>';
        // Langue audio
        echo '<div class="gear-section"><div class="gear-label">Audio préféré</div><div class="gear-row">';
        echo '<select class="gear-select" id="gs-audio" onchange="lsSet(\'pref_audio\',this.value)">';
        echo '<option value="">Auto</option><option value="fra">Français</option><option value="eng">English</option>';
        echo '</select></div></div>';
        // Sous-titres
        echo '<div class="gear-section"><div class="gear-label">Sous-titres préférés</div><div class="gear-row">';
        echo '<select class="gear-select" id="gs-subs" onchange="lsSet(\'pref_subs\',this.value)">';
        echo '<option value="off">Désactivés</option><option value="fra">Français</option><option value="eng">English</option>';
        echo '</select></div></div>';
        // Taille des cartes
        echo '<div class="gear-section"><div class="gear-label">Taille des cartes</div><div class="gear-row"><div class="gear-toggle" id="gt-cardsize">';
        echo '<button class="gear-opt" data-val="130" onclick="setCardSize(\'130\',this)">S</button>';
        echo '<button class="gear-opt active" data-val="180" onclick="setCardSize(\'180\',this)">M</button>';
        echo '<button class="gear-opt" data-val="240" onclick="setCardSize(\'240\',this)">L</button>';
        echo '</div></div></div>';
        echo '</div></div>'; // gear-panel, gear-wrap

        echo '<button class="btn-zip tb-refresh" style="background:transparent;border:1px solid var(--border);color:var(--text-secondary);padding:.38rem .55rem" onclick="reloadAllPosters()" title="Recharger tous les posters de ce dossier">';
        echo '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 2v6h-6"/><path d="M3 12a9 9 0 0115.34-6.36L21 8"/><path d="M3 22v-6h6"/><path d="M21 12a9 9 0 01-15.34 6.36L3 16"/></svg>';
        echo '</button>';

        echo '<a class="btn-zip" href="' . $zipUrl . '">';
        echo '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>';
        echo ' ZIP';
        echo '</a>';
        echo '</div>';
    }

    // ── Continue Watching ──
    echo '<div id="continue-watching" class="cw-section" style="display:none"></div>';

    // ── Grid view (dossiers) ──
    if ($hasGridItems) {
        $gridHidden = isset($_GET['view']) && $_GET['view'] === 'grid' ? '' : ' hidden';
        echo '<div class="grid-wrap' . $gridHidden . '" id="grid-folders">';
        // Parent (..) en grille
        if ($subPath) {
            $parentPath = dirname($subPath);
            $parentUrl = $parentPath === '.' ? $baseUrl : $baseUrl . '?p=' . rawurlencode($parentPath);
            echo '<a class="grid-card" href="' . $parentUrl . '" style="background:rgba(255,255,255,.03)" data-type="folder" data-name="..">';
            echo '<div class="grid-card-bg"><div class="grid-card-letter" style="font-size:2rem">..</div></div>';
            echo '<div class="grid-card-label"><div class="grid-card-title">Retour</div></div>';
            echo '</a>';
        }
        // Look up folder types for all subfolders
        $folderTypes = [];
        if (!empty($folders)) {
            $paths = array_map(fn($f) => $dirPath . '/' . $f['name'], $folders);
            $placeholders = implode(',', array_fill(0, count($paths), '?'));
            $stmt = $db->prepare("SELECT path, folder_type FROM folder_posters WHERE path IN ($placeholders)");
            $stmt->execute($paths);
            foreach ($stmt->fetchAll() as $row) {
                $folderTypes[$row['path']] = $row['folder_type'] ?? 'series';
            }
        }
        foreach ($folders as $idx => $folder) {
            $folderHtml = htmlspecialchars($folder['name']);
            $folderPath = $subPath ? $subPath . '/' . $folder['name'] : $folder['name'];
            $folderUrl = $baseUrl . '?p=' . rawurlencode($folderPath);
            $color = $cardColors[$idx % count($cardColors)];
            $letter = mb_strtoupper(mb_substr($folder['name'], 0, 1));
            $hasVideo = $folder['has_video'] ?? false;
            $dataFolder = $hasVideo ? ' data-folder="' . $folderHtml . '"' : '';
            $folderFullPath = $dirPath . '/' . $folder['name'];
            $folderType = $folderTypes[$folderFullPath] ?? 'series';
            $stagger = $idx < 20 ? round(0.03 * ($idx + 1), 2) : 0;
            $animStyle = $stagger > 0 ? 'animation-delay:' . $stagger . 's;' : 'animation:none;';
            echo '<a class="grid-card" href="' . $folderUrl . '" style="' . $animStyle . 'background:' . $color . '" data-type="folder" data-name="' . $folderHtml . '"' . $dataFolder . ' data-folder-type="' . $folderType . '">';
            echo '<div class="grid-card-bg"><div class="grid-card-letter">' . htmlspecialchars($letter) . '</div></div>';
            echo '<div class="grid-card-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" opacity=".4"><path d="M2 6a2 2 0 012-2h5l2 2h9a2 2 0 012 2v10a2 2 0 01-2 2H4a2 2 0 01-2-2V6z"/></svg></div>';
            if ($hasVideo) {
                echo '<div class="grid-card-ctx" title="Options"><svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/></svg></div>';
            }
            echo '<div class="grid-card-label"><div class="grid-card-title">' . $folderHtml . '</div></div>';
            echo '</a>';
        }
        // Video file cards (movies mode only)
        if ($isMoviesFolder) {
            foreach ($videoFiles as $idx => $vf) {
                $vfHtml = htmlspecialchars($vf['name']);
                $vfPath = $subPath ? $subPath . '/' . $vf['name'] : $vf['name'];
                $vfPlayUrl = $baseUrl . '?p=' . rawurlencode($vfPath) . '&play=1';
                $vfDownloadUrl = $baseUrl . '?p=' . rawurlencode($vfPath);
                $color = $cardColors[($idx + count($folders)) % count($cardColors)];
                $letter = mb_strtoupper(mb_substr($vf['name'], 0, 1));
                $totalIdx = $idx + count($folders);
                $stagger = $totalIdx < 20 ? round(0.03 * ($totalIdx + 1), 2) : 0;
                $animStyle = $stagger > 0 ? 'animation-delay:' . $stagger . 's;' : 'animation:none;';
                echo '<a class="grid-card grid-card-file" href="' . $vfDownloadUrl . '" data-play="' . htmlspecialchars($vfPlayUrl, ENT_QUOTES) . '" style="' . $animStyle . 'background:' . $color . '" data-type="file" data-name="' . $vfHtml . '" data-folder="' . $vfHtml . '" data-size="' . $vf['size'] . '">';
                echo '<div class="grid-card-bg"><div class="grid-card-letter">' . htmlspecialchars($letter) . '</div></div>';
                echo '<div class="grid-card-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:var(--green)"><rect x="2" y="4" width="20" height="16" rx="2"/><polygon points="10 9 15 12 10 15 10 9" fill="currentColor" stroke="none"/></svg></div>';
                echo '<div class="grid-card-ctx" title="Options"><svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/></svg></div>';
                echo '<div class="grid-card-label"><div class="grid-card-title">' . $vfHtml . '</div></div>';
                echo '</a>';
            }
        }
        echo '</div>';
    }

    // ── List view (panel) ──
    echo '<div class="panel" id="list-panel">';

    // Lien parent (..)
    if ($subPath) {
        $parentPath = dirname($subPath);
        $parentUrl = $parentPath === '.' ? $baseUrl : $baseUrl . '?p=' . rawurlencode($parentPath);
        echo '<a class="row" href="' . $parentUrl . '">';
        echo '<div class="row-icon up"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 19V5M5 12l7-7 7 7"/></svg></div>';
        echo '<span class="row-name is-folder">..</span>';
        echo '</a>';
    }

    // Dossiers
    foreach ($folders as $folder) {
        $folderHtml = htmlspecialchars($folder['name']);
        $folderPath = $subPath ? $subPath . '/' . $folder['name'] : $folder['name'];
        $folderUrl = $baseUrl . '?p=' . rawurlencode($folderPath);
        echo '<a class="row row-folder" href="' . $folderUrl . '" data-type="folder" data-name="' . $folderHtml . '">';
        echo '<div class="row-icon folder"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" style="color:var(--accent)"><path d="M2 6a2 2 0 012-2h5l2 2h9a2 2 0 012 2v10a2 2 0 01-2 2H4a2 2 0 01-2-2V6z"/></svg></div>';
        echo '<span class="row-name is-folder">' . $folderHtml . '</span>';
        echo '</a>';
    }

    // Fichiers
    foreach ($files as $file) {
        $fileHtml = htmlspecialchars($file['name']);
        $filePath = $subPath ? $subPath . '/' . $file['name'] : $file['name'];
        $fileUrl = $baseUrl . '?p=' . rawurlencode($filePath);
        $playUrl = $baseUrl . '?p=' . rawurlencode($filePath) . '&play=1';
        $size = format_taille($file['size']);
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $mediaType = get_media_type($file['name']);
        if ($mediaType === 'video') {
            $iconClass = 'vid';
            $iconSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:var(--green)"><rect x="2" y="4" width="20" height="16" rx="2"/><polygon points="10 9 15 12 10 15 10 9" fill="currentColor" stroke="none"/></svg>';
        } elseif ($mediaType === 'audio') {
            $iconClass = 'aud';
            $iconSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:#ab47bc"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>';
        } elseif (in_array($ext, ['jpg','jpeg','png','gif','webp','bmp','svg','tiff','heic','avif','raw','cr2','nef'])) {
            $iconClass = 'img';
            $iconSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:#26c6da"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>';
        } elseif (in_array($ext, ['zip','rar','7z','tar','gz','bz2','xz','tgz','iso'])) {
            $iconClass = 'arc';
            $iconSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:#ef5350"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="11" x2="12" y2="17"/><line x1="9" y1="14" x2="15" y2="14"/></svg>';
        } elseif (reader_kind($file['name']) !== null) {
            $iconClass = 'book';
            $iconSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:#7986cb"><path d="M4 19.5A2.5 2.5 0 016.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 014 19.5v-15A2.5 2.5 0 016.5 2z"/></svg>';
        } else {
            $iconClass = 'file';
            $iconSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:var(--blue)"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>';
        }
        // data-play stocke l'URL play pour le JS de clic configurable ; ?play=1 sur un livre ouvre la liseuse
        // Books get a read arrow like videos, whatever else the folder holds.
        $canPlay = $mediaType || book_readable($file['name']);
        $dataPlay = $canPlay ? ' data-play="' . htmlspecialchars($playUrl, ENT_QUOTES) . '"' : '';
        echo '<a class="row" href="' . $fileUrl . '" title="' . $fileHtml . '" data-type="file" data-name="' . $fileHtml . '" data-size="' . $file['size'] . '"' . $dataPlay . '>';
        echo '<div class="row-icon ' . $iconClass . '">' . $iconSvg . '</div>';
        echo '<span class="row-name">' . $fileHtml . '</span>';
        if ($ext) echo '<span class="row-ext">' . htmlspecialchars($ext) . '</span>';
        echo '<span class="row-meta">' . $size . '</span>';
        if ($canPlay) {
            echo '<span class="btn-play" onclick="event.preventDefault();event.stopPropagation();location.href=\'' . htmlspecialchars($playUrl, ENT_QUOTES) . '\'" title="Lire" aria-label="Lire"><svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><polygon points="5 3 19 12 5 21 5 3"/></svg></span>';
        } else {
            echo '<span class="btn-play-slot"></span>';
        }
        echo '</a>';
    }

    if (empty($folders) && empty($files)) {
        echo '<div class="empty"><span class="empty-icon">&#x1F4ED;</span>Ce dossier est vide</div>';
    }

    // Inject baseUrl for JS
    $subPathJs = $subPath ? 'p=' . rawurlencode($subPath) . '&' : '';
    echo '</div></div>';
    echo '<script>var BASE_URL=' . json_encode($baseUrl) . ',SUB_PATH=' . json_encode($subPathJs) . ';</script>';
    echo <<<'HTML'
<script>
// ── localStorage helpers ──
function lsGet(k,d){try{var v=localStorage.getItem(k);return v!==null?v:d}catch(e){return d}}
function lsSet(k,v){try{localStorage.setItem(k,v)}catch(e){}}

// ── Continue Watching ──
(function(){
    function escHtml(s){var d=document.createElement('div');d.appendChild(document.createTextNode(s));return d.innerHTML;}
    var CW_KEY='sharebox_continue_watching';
    var items;
    try{items=JSON.parse(localStorage.getItem(CW_KEY)||'[]');}catch(e){items=[];}
    if(!items.length)return;
    var cutoff=Date.now()-30*86400000;
    items=items.filter(function(i){return i.timestamp>cutoff&&i.duration>0&&i.position>0;});
    if(!items.length)return;
    items.sort(function(a,b){return b.timestamp-a.timestamp;});
    items=items.slice(0,6);
    var container=document.getElementById('continue-watching');
    if(!container)return;
    container.style.display='';
    var html='<div class="cw-title">Reprendre</div><div class="cw-scroll-wrap"><div class="cw-scroll">';
    items.forEach(function(item){
        var pct=Math.min(99,Math.round((item.position/item.duration)*100));
        var remaining=Math.round((item.duration-item.position)/60);
        var timeLabel=remaining>0?remaining+' min restante'+(remaining>1?'s':''):'Presque terminé';
        html+='<a class="cw-card" href="'+escHtml(item.path)+'">'
            +'<div class="cw-filename">'+escHtml(item.filename)+'</div>'
            +'<div class="cw-meta">'+escHtml(timeLabel)+'</div>'
            +'<div class="cw-bar"><div class="cw-progress" style="width:'+pct+'%"></div></div>'
            +'</a>';
    });
    html+='</div></div>';
    container.innerHTML=html;
})();

// ── Preferences init ──
(function(){
    var q=lsGet('pref_quality','720'), f=lsGet('pref_filter','none'), a=lsGet('pref_audio',''), s=lsGet('pref_subs','off'), c=lsGet('pref_click','play');
    var el;
    el=document.getElementById('gs-quality'); if(el)el.value=q;
    el=document.getElementById('gs-filter');  if(el)el.value=f;
    el=document.getElementById('gs-audio');   if(el)el.value=a;
    el=document.getElementById('gs-subs');    if(el)el.value=s;
    // Click toggle
    document.querySelectorAll('#gt-click .gear-opt').forEach(function(b){
        b.classList.toggle('active',b.dataset.val===c);
    });
    // Card size
    var cs=lsGet('pref_cardsize','180');
    document.querySelectorAll('#gt-cardsize .gear-opt').forEach(function(b){ b.classList.toggle('active',b.dataset.val===cs); });
    var gw=document.getElementById('grid-folders');
    if(gw) gw.style.setProperty('--card-size',cs+'px');
    // View mode
    var vm=lsGet('pref_view','list');
    if(vm==='grid') applyView('grid');
    // Click behavior: redirect video file rows
    if(c==='play'){
        document.querySelectorAll('.row[data-play]').forEach(function(r){
            r.href=r.dataset.play;
        });
        document.querySelectorAll('.grid-card-file[data-play]').forEach(function(r){
            r.href=r.dataset.play;
        });
    }
})();

// ── Settings gear ──
function toggleGear(e){
    e.stopPropagation();
    var p=document.getElementById('gear-panel');
    p.classList.toggle('open');
    document.getElementById('gear-btn').classList.toggle('active',p.classList.contains('open'));
}
document.addEventListener('click',function(e){
    var p=document.getElementById('gear-panel');
    if(p && !e.target.closest('.gear-wrap')) { p.classList.remove('open'); document.getElementById('gear-btn').classList.remove('active'); }
});
function setPref(key,val,btn){
    lsSet('pref_'+key,val);
    btn.parentNode.querySelectorAll('.gear-opt').forEach(function(b){b.classList.remove('active')});
    btn.classList.add('active');
    if(key==='click'){
        document.querySelectorAll('.row[data-play], .grid-card-file[data-play]').forEach(function(r){
            r.href = val==='play' ? r.dataset.play : r.href.split('&play=')[0].split('?play=')[0];
        });
        if(val==='download'){
            document.querySelectorAll('.row[data-play], .grid-card-file[data-play]').forEach(function(r){
                r.href=r.href.replace(/[&?]play=1/,'');
            });
        }
    }
}

// ── Grid/List toggle ──
function toggleView(){
    var grid=document.getElementById('grid-folders');
    if(!grid) return;
    var isGrid=!grid.classList.contains('hidden');
    applyView(isGrid?'list':'grid');
    lsSet('pref_view',isGrid?'list':'grid');
}
function applyView(mode){
    var grid=document.getElementById('grid-folders');
    var panel=document.getElementById('list-panel');
    var toggle=document.getElementById('view-toggle');
    if(!grid) return;
    if(mode==='grid'){
        grid.classList.remove('hidden');
        panel.querySelectorAll('.row-folder').forEach(function(r){r.style.display='none'});
        document.querySelectorAll('.grid-card-file').forEach(function(gc){
            var name = gc.dataset.name;
            panel.querySelectorAll('.row[data-type="file"]').forEach(function(r){
                if(r.dataset.name === name) r.style.display='none';
            });
        });
        var upRow=panel.querySelector('.row:not([data-type])');
        if(upRow) upRow.style.display='none';
        if(toggle) toggle.classList.add('active');
    } else {
        grid.classList.add('hidden');
        panel.querySelectorAll('.row-folder').forEach(function(r){r.style.display=''});
        panel.querySelectorAll('.row[data-type="file"]').forEach(function(r){r.style.display=''});
        var upRow=panel.querySelector('.row:not([data-type])');
        if(upRow) upRow.style.display='';
        if(toggle) toggle.classList.remove('active');
    }
}

// ── Sort & filter ──
function tri(btn, key) {
    document.querySelectorAll('.sort-btn').forEach(b => b.classList.remove('active','desc'));
    const panel = document.getElementById('list-panel');
    const rows = [...panel.querySelectorAll('.row[data-type]')];
    const folders = rows.filter(r => r.dataset.type === 'folder');
    const files = rows.filter(r => r.dataset.type === 'file');
    const prev = btn.dataset.dir || 'asc';
    const dir = btn.dataset.lastKey === key ? (prev === 'asc' ? 'desc' : 'asc') : 'asc';
    btn.dataset.dir = dir;
    btn.dataset.lastKey = key;
    btn.classList.add('active');
    if (dir === 'desc') btn.classList.add('desc');
    const mul = dir === 'asc' ? 1 : -1;
    files.sort((a, b) => {
        if (key === 'size') return mul * (parseInt(a.dataset.size || 0) - parseInt(b.dataset.size || 0));
        return mul * a.dataset.name.localeCompare(b.dataset.name, 'fr', {numeric: true, sensitivity: 'base'});
    });
    const upLink = panel.querySelector('.row:not([data-type])');
    if (upLink) panel.prepend(upLink);
    folders.forEach(f => panel.appendChild(f));
    files.forEach(f => panel.appendChild(f));
    // Also sort grid cards
    const grid = document.getElementById('grid-folders');
    if (grid) {
        const cards = [...grid.querySelectorAll('.grid-card[data-name]')];
        const folderCards = cards.filter(c => c.dataset.type === 'folder' && c.dataset.name !== '..');
        const fileCards = cards.filter(c => c.dataset.type === 'file');
        folderCards.sort((a, b) => mul * a.dataset.name.localeCompare(b.dataset.name, 'fr', {numeric: true, sensitivity: 'base'}));
        fileCards.sort((a, b) => {
            if (key === 'size') return mul * (parseInt(a.dataset.size || 0) - parseInt(b.dataset.size || 0));
            return mul * a.dataset.name.localeCompare(b.dataset.name, 'fr', {numeric: true, sensitivity: 'base'});
        });
        folderCards.forEach(c => grid.appendChild(c));
        fileCards.forEach(c => grid.appendChild(c));
    }
}
function lancerRechercheGlobale(baseUrl, subPath) {
    var q = (document.getElementById('main-search') || {}).value || '';
    q = q.trim();
    if (!q) return;
    var url = baseUrl + '?q=' + encodeURIComponent(q);
    if (subPath) url += '&p=' + encodeURIComponent(subPath);
    window.location = url;
}
function filtrer(q) {
    q = q.toLowerCase();
    document.querySelectorAll('.row[data-type="file"]').forEach(r => {
        r.classList.toggle('hidden', q && !r.dataset.name.toLowerCase().includes(q));
    });
    document.querySelectorAll('.row[data-type="folder"]').forEach(r => {
        r.classList.toggle('hidden', q && !r.dataset.name.toLowerCase().includes(q));
    });
    // Also filter grid cards
    document.querySelectorAll('.grid-card[data-type="folder"]').forEach(r => {
        r.classList.toggle('hidden', q && !r.dataset.name.toLowerCase().includes(q));
    });
    document.querySelectorAll('.grid-card[data-type="file"]').forEach(r => {
        r.classList.toggle('hidden', q && !r.dataset.name.toLowerCase().includes(q));
    });
}

// ── Card size ──
function setCardSize(val,btn){
    lsSet('pref_cardsize',val);
    btn.parentNode.querySelectorAll('.gear-opt').forEach(function(b){b.classList.remove('active')});
    btn.classList.add('active');
    var gw=document.getElementById('grid-folders');
    if(gw) gw.style.setProperty('--card-size',val+'px');
}

// ── Toggle poster on/off (appelé depuis le menu contextuel) ──
function togglePoster(card, folderName) {
    if (card._toggling) return;
    card._toggling = true;
    setTimeout(function(){ card._toggling = false; }, 2000);
    var bg = card.querySelector('.grid-card-bg');
    if (!bg) return;
    if (card.classList.contains('has-poster')) {
        bg.style.backgroundImage = '';
        card.classList.remove('has-poster');
        card.dataset.posterHidden = '1';
        var ov = card.querySelector('.grid-card-overview');
        if (ov) ov.remove();
        var rb = card.querySelector('.grid-card-rating');
        if (rb) rb.remove();
        selectPoster(folderName, '__none__', 0, '', '');
    } else {
        // Reset __none__ → NULL : le daemon va re-fetcher
        var url = BASE_URL + '?' + SUB_PATH + 'tmdb_set=1';
        fetch(url, {
            method: 'POST', credentials: 'same-origin',
            headers: {'Content-Type':'application/json', 'X-Requested-With':'sharebox'},
            body: JSON.stringify({folder: folderName, poster_url: null, tmdb_id: 0, title: '', overview: ''})
        }).then(function(){
            delete card.dataset.posterHidden;
            fetchPosters.polls = 0;
            fetchPosters.pending = true;
            setTimeout(fetchPosters, 5000);
        }).catch(function(){});
    }
}

// ── Reload all posters ──
function reloadAllPosters() {
    if (!confirm('Supprimer le cache posters de ce dossier et tout re-chercher sur TMDB ?')) return;
    var url = BASE_URL + '?' + SUB_PATH + 'tmdb_reload=1';
    fetch(url, {method:'POST', credentials:'same-origin', headers:{'X-Requested-With':'sharebox'}})
        .then(function(r){ return r.json(); })
        .then(function(d){
            if (d.success) location.reload();
        })
        .catch(function(){ alert('Erreur'); });
}

// ── TMDB poster fetching ──
(function(){
    var cards = document.querySelectorAll('.grid-card[data-folder]');
    if (!cards.length) return;

    // O(1) card lookup by folder name
    var cardMap = {};
    // Décoder les entités HTML pour matcher les noms bruts renvoyés par l'API ?posters=1
    var _decodeEl = document.createElement('textarea');
    function decodeHtmlEntities(s) { _decodeEl.innerHTML = s; return _decodeEl.value; }
    cards.forEach(function(c){ cardMap[decodeHtmlEntities(c.getAttribute('data-folder'))] = c; });

    // Lazy loading via IntersectionObserver
    function loadPosterImage(card, url, retried) {
        if (card.classList.contains('has-poster')) return;
        var img = new Image();
        var timeout = setTimeout(function(){
            img.src = '';
            if (!retried) { setTimeout(function(){ loadPosterImage(card, url, true); }, 5000); }
            else { card.classList.add('poster-resolved', 'poster-broken'); card.removeAttribute('data-poster'); }
        }, 15000);
        img.onload = function(){
            clearTimeout(timeout);
            if (card.classList.contains('has-poster')) return;
            var currentUrl = card.getAttribute('data-poster') || url;
            var bg = card.querySelector('.grid-card-bg');
            if (bg) { bg.style.backgroundImage = 'url(' + currentUrl + ')'; }
            card.classList.add('has-poster');
            card.removeAttribute('data-poster');
        };
        img.onerror = function(){
            clearTimeout(timeout);
            if (!retried) { setTimeout(function(){ loadPosterImage(card, url, true); }, 10000); }
            else { card.classList.add('poster-resolved', 'poster-broken'); card.removeAttribute('data-poster'); }
        };
        img.src = url;
    }
    var observer = window.IntersectionObserver ? new IntersectionObserver(function(entries){
        entries.forEach(function(e){
            if (!e.isIntersecting) return;
            var card = e.target;
            var url = card.getAttribute('data-poster');
            if (!url) return;
            loadPosterImage(card, url, false);
            observer.unobserve(card);
        });
    }, {rootMargin: '200px'}) : null;

    var MAX_POLLS = 30;
    var SCHEDULE = [3000,5000,5000,10000,10000,15000,30000,30000,30000,30000];
    fetchPosters.polls = 0;
    fetchPosters.inFlight = false;
    fetchPosters.pending = false;
    fetchPosters.errors = 0;

    function fetchPosters() {
        if (fetchPosters.inFlight) return;
        if (fetchPosters.polls >= MAX_POLLS) return;
        fetchPosters.inFlight = true;
        var url = BASE_URL + '?' + SUB_PATH + 'posters=1';
        fetch(url, {credentials:'same-origin'})
            .then(function(r){
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function(d){
                fetchPosters.inFlight = false;
                fetchPosters.errors = 0;
                if (!d.posters) return;
                Object.keys(d.posters).forEach(function(name){
                    var info = d.posters[name];
                    var card = cardMap[name];
                    if (!card) return;
                    if (info.hidden) {
                        card.dataset.posterHidden = '1';
                        return;
                    }
                    if (info.pending_ai) {
                        if (!card.querySelector('.grid-card-ai-pending')) {
                            var ai = document.createElement('div');
                            ai.className = 'grid-card-ai-pending';
                            var aiSvg = document.createElementNS('http://www.w3.org/2000/svg','svg');
                            aiSvg.setAttribute('viewBox','0 0 24 24'); aiSvg.setAttribute('fill','none');
                            aiSvg.setAttribute('stroke','currentColor'); aiSvg.setAttribute('stroke-width','2');
                            var aiPath = document.createElementNS('http://www.w3.org/2000/svg','path');
                            aiPath.setAttribute('d','M21 12a9 9 0 11-6.22-8.57');
                            aiSvg.appendChild(aiPath);
                            var aiText = document.createElement('span');
                            aiText.textContent = 'V\u00e9rification IA\nen attente';
                            ai.appendChild(aiSvg); ai.appendChild(aiText);
                            card.appendChild(ai);
                        }
                        return;
                    }
                    var oldAi = card.querySelector('.grid-card-ai-pending');
                    if (oldAi) oldAi.remove();
                    var poster = info.poster;
                    var tmdbTitle = info.title || null;
                    var overview = info.overview || null;
                    var year = info.year || null;
                    var rating = info.rating || 0;
                    if (poster) {
                        if (observer) {
                            card.setAttribute('data-poster', poster);
                            observer.observe(card);
                        } else {
                            var bg = card.querySelector('.grid-card-bg');
                            if (bg) { bg.style.backgroundImage = 'url(' + poster + ')'; }
                            card.classList.add('has-poster');
                        }
                        // Confidence dot
                        var conf = info.confidence || 0;
                        if (conf > 0 && conf < 100) {
                            var dot = card.querySelector('.grid-card-confidence') || document.createElement('div');
                            dot.className = 'grid-card-confidence';
                            dot.style.background = conf >= 80 ? '#3ddc84' : conf >= 50 ? '#f0a030' : '#e8453c';
                            dot.title = conf + '% confidence';
                            if (!dot.parentNode) card.appendChild(dot);
                        }
                        // Rating badge
                        if (rating >= 1) {
                            var oldBadge = card.querySelector('.grid-card-rating');
                            if (!oldBadge) {
                                var badge = document.createElement('div');
                                badge.className = 'grid-card-rating';
                                badge.textContent = '\u2605 ' + rating.toFixed(1);
                                card.appendChild(badge);
                            }
                        }
                        // Badge vu
                        if (info.watched && !card.querySelector('.grid-card-watched')) {
                            var wb = document.createElement('div');
                            wb.className = 'grid-card-watched';
                            wb.title = 'Vu';
                            wb.textContent = '✓';
                            card.appendChild(wb);
                        } else {
                            var existing = card.querySelector('.grid-card-watched');
                            if (existing) existing.remove();
                        }
                    }
                    // Flag duplicate posters (same poster shared across 5+ entries)
                    if (info.duplicate) {
                        card.style.borderColor = 'rgba(239,83,80,.3)';
                        card.title = (card.title ? card.title + ' — ' : '') + 'Poster identique sur plusieurs entrées';
                    }
                    if (overview) {
                        var existOv = card.querySelector('.grid-card-overview');
                        if (existOv) existOv.remove();
                    }
                    if (overview) {
                        var ov = document.createElement('div');
                        ov.className = 'grid-card-overview';
                        var ovTitle = document.createElement('div');
                        ovTitle.className = 'grid-card-overview-title';
                        ovTitle.textContent = tmdbTitle || name;
                        if (year) {
                            var ovMeta = document.createElement('div');
                            ovMeta.className = 'grid-card-overview-meta';
                            ovMeta.textContent = year;
                            ov.appendChild(ovTitle);
                            ov.appendChild(ovMeta);
                        } else {
                            ov.appendChild(ovTitle);
                        }
                        var ovText = document.createElement('div');
                        ovText.className = 'grid-card-overview-text';
                        ovText.textContent = overview;
                        ov.appendChild(ovText);
                        card.appendChild(ov);
                    }
                });
                fetchPosters.pending = d.pending > 0;
                if (d.pending > 0 && fetchPosters.polls < MAX_POLLS) {
                    var delay = SCHEDULE[Math.min(fetchPosters.polls, SCHEDULE.length - 1)];
                    fetchPosters.polls++;
                    setTimeout(fetchPosters, delay);
                } else {
                    // Stops shimmer: soit pending=0, soit MAX_POLLS atteint (worker crash/bloqué)
                    document.querySelectorAll('.grid-card:not(.has-poster)').forEach(function(c){ c.classList.add('poster-resolved'); });
                    fetchPosters.pending = false;
                }
            })
            .catch(function(e){
                fetchPosters.inFlight = false;
                fetchPosters.errors++;
                if (fetchPosters.errors < 3) {
                    setTimeout(fetchPosters, 5000 * fetchPosters.errors);
                }
            });
    }
    fetchPosters();
    // Safety poll toutes les 30s — seulement s'il y a des posters pending (sans reset du backoff)
    var safetyInterval = setInterval(function() {
        if (!document.hidden && !fetchPosters.inFlight && fetchPosters.pending && fetchPosters.polls >= MAX_POLLS) {
            fetchPosters.polls = MAX_POLLS - 1; // Un seul poll supplémentaire
            fetchPosters();
        } else if (!fetchPosters.pending) {
            clearInterval(safetyInterval);
        }
    }, 30000);
    document.addEventListener('visibilitychange', function() {
        if (!document.hidden && !fetchPosters.inFlight && fetchPosters.pending) {
            fetchPosters.polls = 0;
            fetchPosters();
        }
    });
})();

// ── Mobile: long-press shows overview, tap navigates directly ──
if(window.matchMedia('(hover:none) and (pointer:coarse)').matches){(function(){
    var _lpTimer=null,_lpCard=null,_lpMoved=false;
    function closeAll(){document.querySelectorAll('.grid-card.ov-open').forEach(function(c){c.classList.remove('ov-open')})}
    document.addEventListener('touchstart',function(e){
        var card=e.target.closest('.grid-card');
        if(!card||!card.querySelector('.grid-card-overview')||e.target.closest('.grid-card-ctx')){_lpCard=null;return}
        _lpCard=card;_lpMoved=false;
        _lpTimer=setTimeout(function(){
            if(_lpMoved)return;
            _lpCard=null; // consumed — prevent click navigation
            closeAll();card.classList.add('ov-open');
        },400);
    },{passive:true});
    document.addEventListener('touchmove',function(){_lpMoved=true;if(_lpTimer){clearTimeout(_lpTimer);_lpTimer=null}},{passive:true});
    document.addEventListener('touchend',function(){if(_lpTimer){clearTimeout(_lpTimer);_lpTimer=null}},{passive:true});
    document.addEventListener('click',function(e){
        var card=e.target.closest('.grid-card');
        // Close any open overview when tapping elsewhere
        if(!card||e.target.closest('.grid-card-ctx')){closeAll();return}
        // If long-press consumed the card ref, block navigation (overview just opened)
        if(!_lpCard&&card.classList.contains('ov-open')){e.preventDefault();return}
        // Tap on card with overview open → close it and navigate
        if(card.classList.contains('ov-open'))closeAll();
    });
    var _scrollTimer=null;
    window.addEventListener('scroll',function(){if(_scrollTimer)return;_scrollTimer=requestAnimationFrame(function(){_scrollTimer=null;closeAll()})},{passive:true});
})();}

// ── Poster picker modal ──
function openPosterPicker(folderName) {
    var old = document.querySelector('.poster-modal');
    if (old) old.remove();
    var modal = document.createElement('div');
    modal.className = 'poster-modal';
    var card = document.createElement('div');
    card.className = 'poster-modal-card';
    var h3 = document.createElement('h3');
    h3.textContent = folderName;
    card.appendChild(h3);
    // Search bar
    var searchRow = document.createElement('div');
    searchRow.style.cssText = 'display:flex;gap:.4rem;margin-bottom:.7rem';
    var searchInput = document.createElement('input');
    searchInput.className = 'search-box';
    searchInput.style.cssText = 'flex:1;width:auto';
    searchInput.placeholder = 'Rechercher...';
    // Nettoyer le nom pour la recherche : retirer extension, tags techniques, crochets, tirets de release
    var cleanName = folderName.replace(/\.(mkv|avi|mp4|m4v|mov|wmv|flv|webm|ts|m2ts|mpg|mpeg)$/i, '');
    cleanName = cleanName.replace(/[\[\(].*?[\]\)]/g, ''); // [Torrent911], (2024), etc.
    cleanName = cleanName.replace(/\b(MULTI|VOSTFR|VFF|VF2?|FRENCH|TRUEFRENCH|SUBFRENCH|ENGLISH|MULTi)\b.*/i, '');
    cleanName = cleanName.replace(/\b(BluRay|BDRip|WEB[-.]?DL|WEB[-.]?Rip|HDRip|DVDRip|DVDRIP|HDTV|WEB|Remux|REPACK)\b.*/i, '');
    cleanName = cleanName.replace(/\b(x264|x265|h264|h265|HEVC|AVC|AAC|AC3|DTS|FLAC|10bit|HDR|HDR10|SDR|2160p|1080p|720p|480p|4K|UHD)\b.*/i, '');
    cleanName = cleanName.replace(/[-._]+/g, ' ').replace(/\s{2,}/g, ' ').trim();
    searchInput.value = cleanName || folderName;
    // Type toggle : Tous / Séries / Films / Web
    var typeRow = document.createElement('div');
    typeRow.style.cssText = 'display:flex;gap:.3rem;margin-bottom:.5rem';
    var currentType = 'multi';
    ['multi', 'tv', 'movie', 'web'].forEach(function(t) {
        var btn = document.createElement('button');
        btn.className = 'poster-modal-close';
        btn.style.cssText = 'flex:1;margin:0;padding:.25rem .4rem;font-size:.72rem;' + (t === 'multi' ? 'background:rgba(240,160,48,.15);border-color:var(--accent);color:var(--accent);' : '');
        btn.textContent = t === 'multi' ? 'Tous' : (t === 'tv' ? 'S\u00e9ries' : (t === 'movie' ? 'Films' : 'Web'));
        btn.dataset.tmdbType = t;
        btn.onclick = function() {
            currentType = t;
            typeRow.querySelectorAll('button').forEach(function(b) {
                b.style.background = b.dataset.tmdbType === t ? 'rgba(240,160,48,.15)' : '';
                b.style.borderColor = b.dataset.tmdbType === t ? 'var(--accent)' : '';
                b.style.color = b.dataset.tmdbType === t ? 'var(--accent)' : '';
            });
            doSearch(searchInput.value);
        };
        typeRow.appendChild(btn);
    });
    card.appendChild(typeRow);
    var searchBtn = document.createElement('button');
    searchBtn.className = 'btn-zip';
    searchBtn.style.cssText = 'padding:.3rem .7rem;font-size:.78rem';
    searchBtn.textContent = 'Chercher';
    searchRow.appendChild(searchInput);
    searchRow.appendChild(searchBtn);
    card.appendChild(searchRow);
    var grid = document.createElement('div');
    grid.className = 'poster-modal-grid';
    grid.textContent = 'Recherche...';
    card.appendChild(grid);
    var btnRow = document.createElement('div');
    btnRow.style.cssText = 'display:flex;gap:.5rem;margin-top:1rem';
    var noneBtn = document.createElement('button');
    noneBtn.className = 'poster-modal-close';
    noneBtn.style.cssText = 'color:var(--red);border-color:rgba(239,83,80,.2)';
    noneBtn.textContent = 'Pas d\'image';
    noneBtn.onclick = function(){ selectPoster(folderName, '__none__', 0, '', ''); modal.remove(); };
    var closeBtn = document.createElement('button');
    closeBtn.className = 'poster-modal-close';
    closeBtn.textContent = 'Fermer';
    closeBtn.onclick = function(){ modal.remove(); };
    btnRow.appendChild(noneBtn);
    btnRow.appendChild(closeBtn);
    card.appendChild(btnRow);
    modal.appendChild(card);
    modal.addEventListener('click', function(e){ if (e.target === modal) modal.remove(); });
    modal._escHandler = function(e){ if (e.key === 'Escape') { modal.remove(); document.removeEventListener('keydown', modal._escHandler); } };
    document.addEventListener('keydown', modal._escHandler);
    document.body.appendChild(modal);
    searchInput.focus();
    searchInput.select();
    var webAllResults = [], webOffset = 0;
    var searchAbort = null;
    function doSearch(query) {
        grid.innerHTML = '';
        grid.textContent = 'Recherche...';
        if (searchAbort) searchAbort.abort();
        searchAbort = new AbortController();
        var timer = setTimeout(function(){ searchAbort.abort(); }, 12000);
        var url;
        if (currentType === 'web') {
            url = BASE_URL + '?' + SUB_PATH + 'web_search=' + encodeURIComponent(query);
        } else {
            url = BASE_URL + '?' + SUB_PATH + 'tmdb_search=' + encodeURIComponent(query) + '&tmdb_type=' + currentType;
        }
        fetch(url, {credentials:'same-origin', signal: searchAbort.signal})
            .then(function(r){ clearTimeout(timer); return r.json(); })
            .then(function(results){
                grid.innerHTML = '';
                if (currentType === 'web') {
                    webAllResults = results;
                    webOffset = 0;
                    showWebPage();
                } else {
                    renderResults(results, folderName, modal, grid);
                }
            })
            .catch(function(e){ clearTimeout(timer); if (e.name !== 'AbortError') { grid.innerHTML = ''; grid.textContent = 'Erreur de recherche'; } });
    }
    function showWebPage() {
        var oldMore = grid.querySelector('.poster-modal-more');
        if (oldMore) oldMore.remove();
        if (!webAllResults.length && webOffset === 0) {
            grid.textContent = 'Aucun résultat. Essayez un autre nom.';
            return;
        }
        var page = webAllResults.slice(webOffset, webOffset + 12);
        webOffset += page.length;
        page.forEach(function(r) {
            var item = document.createElement('div');
            item.className = 'poster-modal-item';
            if (r.portrait) item.classList.add('poster-portrait');
            var img = document.createElement('img');
            img.src = r.poster;
            img.alt = r.title;
            img.loading = 'lazy';
            item.appendChild(img);
            var info = document.createElement('div');
            info.className = 'poster-modal-info';
            info.textContent = r.title;
            item.onclick = function(){
                if (item.classList.contains('poster-loading')) return;
                item.classList.add('poster-loading');
                info.textContent = 'Téléchargement...';
                fetch(BASE_URL + '?' + SUB_PATH + 'web_poster_save=1', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/json', 'X-Requested-With': 'sharebox'},
                    body: JSON.stringify({image_url: r.poster_w300})
                })
                .then(function(resp){ return resp.json(); })
                .then(function(data){
                    if (data.poster_url) {
                        selectPoster(folderName, data.poster_url, 0, r.title, r.overview || '', null, 0);
                        modal.remove();
                    } else {
                        item.classList.remove('poster-loading');
                        info.textContent = data.error || 'Erreur';
                    }
                })
                .catch(function(){
                    item.classList.remove('poster-loading');
                    info.textContent = 'Erreur réseau';
                });
            };
            item.appendChild(info);
            grid.appendChild(item);
        });
        if (webOffset < webAllResults.length) {
            var remaining = webAllResults.length - webOffset;
            var more = document.createElement('div');
            more.className = 'poster-modal-more';
            more.textContent = 'Voir plus (' + remaining + ' images)';
            more.onclick = function(){ showWebPage(); };
            grid.appendChild(more);
        }
    }
    searchBtn.onclick = function(){ doSearch(searchInput.value); };
    searchInput.addEventListener('keydown', function(e){ if (e.key === 'Enter') doSearch(searchInput.value); });
    doSearch(cleanName || folderName);
}
function renderResults(results, folderName, modal, grid) {
    if (!results.length) { grid.textContent = 'Aucun résultat. Essayez un autre nom.'; return; }
    results.forEach(function(r){
        var item = document.createElement('div');
        item.className = 'poster-modal-item';
        item.onclick = function(){ selectPoster(folderName, r.poster_w300, r.id, r.title, r.overview, r.year || null, r.rating || 0); modal.remove(); };
        var img = document.createElement('img');
        img.src = r.poster;
        img.alt = r.title;
        img.loading = 'lazy';
        item.appendChild(img);
        var info = document.createElement('div');
        info.className = 'poster-modal-info';
        info.textContent = r.title + (r.year ? ' (' + r.year + ')' : '');
        item.appendChild(info);
        grid.appendChild(item);
    });
}
function selectPoster(folderName, posterUrl, tmdbId, title, overview, year, rating) {
    var url = BASE_URL + '?' + SUB_PATH + 'tmdb_set=1';
    var card = document.querySelector('.grid-card[data-folder="'+CSS.escape(folderName)+'"]');
    var prevBg = card ? (card.querySelector('.grid-card-bg') || {}).style.backgroundImage : '';
    var hadPoster = card ? card.classList.contains('has-poster') : false;
    fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {'Content-Type':'application/json', 'X-Requested-With':'sharebox'},
        body: JSON.stringify({folder: folderName, poster_url: posterUrl, tmdb_id: tmdbId, title: title, overview: overview || '', year: year || null, rating: rating || 0})
    }).then(function(r){ if (!r.ok) throw new Error(r.status); })
    .catch(function(){
        console.warn('selectPoster failed for', folderName);
        // Revert UI on failure
        if (card) {
            var bg = card.querySelector('.grid-card-bg');
            if (bg) bg.style.backgroundImage = prevBg || '';
            if (hadPoster) card.classList.add('has-poster');
            else card.classList.remove('has-poster');
        }
    });
    if (!card) return;
    var bg = card.querySelector('.grid-card-bg');
    // Supprimer l'ancien overlay, badge et dot confiance
    var oldOv = card.querySelector('.grid-card-overview');
    if (oldOv) oldOv.remove();
    var oldBadge = card.querySelector('.grid-card-rating');
    if (oldBadge) oldBadge.remove();
    var oldDot = card.querySelector('.grid-card-confidence');
    if (oldDot) oldDot.remove();
    if (posterUrl === '__none__') {
        if (bg) { bg.style.backgroundImage = ''; }
        card.classList.remove('has-poster');
    } else {
        if (bg) { bg.style.backgroundImage = 'url(' + posterUrl + ')'; }
        card.classList.add('has-poster');
        if (rating >= 1) {
            var badge = document.createElement('div');
            badge.className = 'grid-card-rating';
            badge.textContent = '\u2605 ' + parseFloat(rating).toFixed(1);
            card.appendChild(badge);
        }
        if (overview) {
            var ov = document.createElement('div');
            ov.className = 'grid-card-overview';
            var ovTitle = document.createElement('div');
            ovTitle.className = 'grid-card-overview-title';
            ovTitle.textContent = title || folderName;
            if (year) {
                var ovMeta = document.createElement('div');
                ovMeta.className = 'grid-card-overview-meta';
                ovMeta.textContent = year;
                ov.appendChild(ovTitle);
                ov.appendChild(ovMeta);
            } else {
                ov.appendChild(ovTitle);
            }
            var ovText = document.createElement('div');
            ovText.className = 'grid-card-overview-text';
            ovText.textContent = overview;
            ov.appendChild(ovText);
            card.appendChild(ov);
        }
    }
}

// ── Card dropdown menu (event delegation — no inline onclick) ──
document.addEventListener('click', function(e) {
    var ctx = e.target.closest('.grid-card-ctx');
    if (ctx) {
        e.preventDefault();
        e.stopPropagation();
        var card = ctx.closest('.grid-card');
        toggleCardMenu(ctx, card ? card.dataset.name : '');
        return;
    }
    if (!e.target.closest('.grid-card-menu')) {
        var openMenu = document.querySelector('.grid-card-menu');
        if (openMenu) openMenu.remove();
        document.querySelectorAll('.grid-card-ctx').forEach(function(b){ b.dataset.menuOpen = ''; });
        document.querySelectorAll('.grid-card.menu-elevated').forEach(function(c){ c.classList.remove('menu-elevated'); });
    }
});
function toggleCardMenu(btn, folderName) {
    var old = document.querySelector('.grid-card-menu');
    if (old) { old.remove(); }
    document.querySelectorAll('.grid-card.menu-elevated').forEach(function(c){ c.classList.remove('menu-elevated'); });
    if (btn.dataset.menuOpen === '1') { btn.dataset.menuOpen = ''; return; }
    document.querySelectorAll('.grid-card-ctx').forEach(function(b){ b.dataset.menuOpen = ''; });
    btn.dataset.menuOpen = '1';
    // Élever la carte pour que le menu ne soit pas masqué par les cartes suivantes
    var parentCard = btn.closest('.grid-card');
    if (parentCard) parentCard.classList.add('menu-elevated');

    var menu = document.createElement('div');
    menu.className = 'grid-card-menu open';
    // Flip menu up if near bottom of viewport
    requestAnimationFrame(function(){
        var mr = menu.getBoundingClientRect();
        if (mr.bottom > window.innerHeight - 8) menu.classList.add('flip-up');
    });

    // Item 1: Changer le poster
    var item1 = document.createElement('div');
    item1.className = 'grid-card-menu-item';
    var svg1 = document.createElementNS('http://www.w3.org/2000/svg','svg');
    svg1.setAttribute('viewBox','0 0 24 24'); svg1.setAttribute('fill','none');
    svg1.setAttribute('stroke','currentColor'); svg1.setAttribute('stroke-width','2');
    var rect1 = document.createElementNS('http://www.w3.org/2000/svg','rect');
    rect1.setAttribute('x','3'); rect1.setAttribute('y','3'); rect1.setAttribute('width','18'); rect1.setAttribute('height','18'); rect1.setAttribute('rx','2');
    var circle1 = document.createElementNS('http://www.w3.org/2000/svg','circle');
    circle1.setAttribute('cx','8.5'); circle1.setAttribute('cy','8.5'); circle1.setAttribute('r','1.5');
    var poly1 = document.createElementNS('http://www.w3.org/2000/svg','polyline');
    poly1.setAttribute('points','21 15 16 10 5 21');
    svg1.appendChild(rect1); svg1.appendChild(circle1); svg1.appendChild(poly1);
    item1.appendChild(svg1);
    var span1 = document.createElement('span');
    span1.textContent = 'Changer le poster';
    item1.appendChild(span1);
    item1.onclick = function(e) { e.preventDefault(); e.stopPropagation(); menu.remove(); btn.dataset.menuOpen = ''; openPosterPicker(folderName); };
    menu.appendChild(item1);

    var card = btn.closest('.grid-card');

    // Item 2: Folder type toggle (only for folder cards)
    if (card && card.dataset.type === 'folder') {
        var currentType = card.dataset.folderType || 'series';
        var item2 = document.createElement('div');
        item2.className = 'grid-card-menu-item';
        var nextType = currentType === 'movies' ? 'series' : 'movies';
        // Icon: TV for series, film clap for movies (shows target type)
        var svg2 = document.createElementNS('http://www.w3.org/2000/svg','svg');
        svg2.setAttribute('viewBox','0 0 24 24'); svg2.setAttribute('fill','none');
        svg2.setAttribute('stroke','currentColor'); svg2.setAttribute('stroke-width','2');
        if (nextType === 'movies') {
            // Film clap icon → "passer en films"
            var p2a = document.createElementNS('http://www.w3.org/2000/svg','path');
            p2a.setAttribute('d','M4 20h16a2 2 0 002-2V8H2v10a2 2 0 002 2z');
            var p2b = document.createElementNS('http://www.w3.org/2000/svg','path');
            p2b.setAttribute('d','M2 8l4-4h4l-4 4M10 8l4-4h4l-4 4M18 8l4-4');
            svg2.appendChild(p2a); svg2.appendChild(p2b);
        } else {
            // TV icon → "passer en séries"
            var r2 = document.createElementNS('http://www.w3.org/2000/svg','rect');
            r2.setAttribute('x','2'); r2.setAttribute('y','7'); r2.setAttribute('width','20'); r2.setAttribute('height','15'); r2.setAttribute('rx','2');
            var p2a = document.createElementNS('http://www.w3.org/2000/svg','polyline');
            p2a.setAttribute('points','17 2 12 7 7 2');
            svg2.appendChild(r2); svg2.appendChild(p2a);
        }
        item2.appendChild(svg2);
        var span2 = document.createElement('span');
        span2.textContent = nextType === 'movies' ? 'Passer en mode Films' : 'Passer en mode S\u00e9ries';
        item2.appendChild(span2);
        item2.onclick = function(e) {
            e.preventDefault(); e.stopPropagation();
            menu.remove(); btn.dataset.menuOpen = '';
            setFolderType(folderName, nextType, card);
        };
        menu.appendChild(item2);
    }

    // Item 3: AI recheck — visible avec ou sans poster (sauf si masqué par l'utilisateur)
    var isHidden = card && card.dataset.posterHidden === '1';
    if (card && !isHidden) {
        var item3 = document.createElement('div');
        item3.className = 'grid-card-menu-item';
        var svg3 = document.createElementNS('http://www.w3.org/2000/svg','svg');
        svg3.setAttribute('viewBox','0 0 24 24'); svg3.setAttribute('fill','none');
        svg3.setAttribute('stroke','currentColor'); svg3.setAttribute('stroke-width','2');
        var path3 = document.createElementNS('http://www.w3.org/2000/svg','path');
        path3.setAttribute('d','M21 2v6h-6');
        var path3b = document.createElementNS('http://www.w3.org/2000/svg','path');
        path3b.setAttribute('d','M21 13a9 9 0 11-3-7.7L21 8');
        svg3.appendChild(path3); svg3.appendChild(path3b);
        item3.appendChild(svg3);
        var span3 = document.createElement('span');
        span3.textContent = card.classList.contains('has-poster') ? 'V\u00e9rifier avec l\u2019IA' : 'Chercher avec l\u2019IA';
        item3.appendChild(span3);
        item3.onclick = function(e) {
            e.preventDefault(); e.stopPropagation();
            menu.remove(); btn.dataset.menuOpen = '';
            requestAIRecheck(folderName);
        };
        menu.appendChild(item3);
    }

    // Item 4: Masquer/Réafficher le poster
    var hasPosterNow = card && card.classList.contains('has-poster');
    var wasHidden    = card && card.dataset.posterHidden === '1';
    if (card && (hasPosterNow || wasHidden)) {
        var item4 = document.createElement('div');
        item4.className = 'grid-card-menu-item';
        var svg4 = document.createElementNS('http://www.w3.org/2000/svg','svg');
        svg4.setAttribute('viewBox','0 0 24 24'); svg4.setAttribute('fill','none');
        svg4.setAttribute('stroke','currentColor'); svg4.setAttribute('stroke-width','2');
        if (hasPosterNow) {
            // eye-off
            var p4a = document.createElementNS('http://www.w3.org/2000/svg','path');
            p4a.setAttribute('d','M17.94 17.94A10.07 10.07 0 0112 20c-7 0-11-8-11-8a18.45 18.45 0 015.06-5.94M9.9 4.24A9.12 9.12 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19m-6.72-1.07a3 3 0 11-4.24-4.24');
            var p4b = document.createElementNS('http://www.w3.org/2000/svg','line');
            p4b.setAttribute('x1','1'); p4b.setAttribute('y1','1'); p4b.setAttribute('x2','23'); p4b.setAttribute('y2','23');
            svg4.appendChild(p4a); svg4.appendChild(p4b);
        } else {
            // eye-on
            var p4a = document.createElementNS('http://www.w3.org/2000/svg','path');
            p4a.setAttribute('d','M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z');
            var p4b = document.createElementNS('http://www.w3.org/2000/svg','circle');
            p4b.setAttribute('cx','12'); p4b.setAttribute('cy','12'); p4b.setAttribute('r','3');
            svg4.appendChild(p4a); svg4.appendChild(p4b);
        }
        item4.appendChild(svg4);
        var span4 = document.createElement('span');
        span4.textContent = hasPosterNow ? 'Masquer le poster' : 'R\u00e9afficher le poster';
        item4.appendChild(span4);
        item4.onclick = function(e) {
            e.preventDefault(); e.stopPropagation();
            menu.remove(); btn.dataset.menuOpen = '';
            togglePoster(card, folderName);
        };
        menu.appendChild(item4);
    }

    card.appendChild(menu);
    // Repositionner vers le haut si le menu déborde du viewport
    requestAnimationFrame(function() {
        var r = menu.getBoundingClientRect();
        if (r.bottom > window.innerHeight) {
            menu.style.top = 'auto';
            menu.style.bottom = 'calc(.5rem + 30px)';
        }
    });
}

function setFolderType(folderName, type, card) {
    var url = BASE_URL + '?' + SUB_PATH + 'folder_type_set=1';
    fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: {'Content-Type':'application/json', 'X-Requested-With':'sharebox'},
        body: JSON.stringify({folder: folderName, folder_type: type})
    }).then(function(r){ return r.json(); }).then(function(d){
        if (d.success && card) {
            card.dataset.folderType = type;
        }
    }).catch(function(){});
}

function requestAIRecheck(name) {
    var url = BASE_URL + '?' + SUB_PATH + 'ai_recheck=1';
    fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: {'Content-Type':'application/json', 'X-Requested-With':'sharebox'},
        body: JSON.stringify({name: name})
    }).then(function(r){ return r.json(); }).then(function(d){
        if (d.success) {
            var card = document.querySelector('.grid-card[data-folder="'+CSS.escape(name)+'"]');
            if (card && !card.querySelector('.grid-card-ai-pending')) {
                var ai = document.createElement('div');
                ai.className = 'grid-card-ai-pending';
                var aiSvg = document.createElementNS('http://www.w3.org/2000/svg','svg');
                aiSvg.setAttribute('viewBox','0 0 24 24'); aiSvg.setAttribute('fill','none');
                aiSvg.setAttribute('stroke','currentColor'); aiSvg.setAttribute('stroke-width','2');
                var aiPath = document.createElementNS('http://www.w3.org/2000/svg','path');
                aiPath.setAttribute('d','M21 12a9 9 0 11-6.22-8.57');
                aiSvg.appendChild(aiPath);
                var aiText = document.createElement('span');
                aiText.textContent = 'V\u00e9rification IA\nau prochain scan';
                ai.appendChild(aiSvg); ai.appendChild(aiText);
                card.appendChild(ai);
                // Masquer le spinner après 3s — le badge reste mais sans animation
                setTimeout(function() {
                    aiSvg.style.animation = 'none';
                    aiSvg.style.opacity = '0.5';
                }, 3000);
            }
        }
    }).catch(function(){});
}

</script>
</body>
</html>
HTML;
}


/**
 * Affiche le formulaire de mot de passe
 */
function afficher_formulaire_mdp(string $name, string $erreur = ''): void {
    $nameHtml = htmlspecialchars($name);
    $css = css_public();
    $erreurHtml = $erreur
        ? '<div class="error-msg">' . htmlspecialchars($erreur) . '</div>'
        : '';

    echo <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0c0e14">
    <link rel="manifest" href="/share/manifest.json">
    <link rel="icon" type="image/svg+xml" href="/share/favicon.svg">
    <title>Accès protégé</title>
    <style>{$css}
    .page { position: relative; z-index: 1; display: flex; justify-content: center; align-items: center; min-height: 100vh; padding: 1.5rem; }
    .card { background: rgba(26,29,40,.85); border: 1px solid rgba(255,255,255,.08); border-radius: var(--radius-lg); backdrop-filter: blur(16px); padding: 2.5rem 2rem; max-width: 380px; width: 100%; text-align: center; }
    .card-icon { width: 56px; height: 56px; background: var(--accent-soft); border-radius: var(--radius-md); display: flex; align-items: center; justify-content: center; margin: 0 auto 1.2rem; font-size: 1.6rem; }
    .card h2 { font-size: 1.2rem; font-weight: 700; margin-bottom: .3rem; color: #fff; }
    .card .filename { color: var(--text-secondary); font-size: .88rem; margin-bottom: 1.5rem; word-break: break-all; }
    .error-msg { background: rgba(239,83,80,.1); border: 1px solid rgba(239,83,80,.15); color: var(--red); border-radius: var(--radius-sm); padding: .5rem .8rem; font-size: .85rem; margin-bottom: 1rem; }
    input[type=password] { width: 100%; padding: .75rem 1rem; border: 1px solid rgba(255,255,255,.1); border-radius: var(--radius-md); background: var(--bg-deep); color: var(--text-primary); font-family: var(--font-sans); font-size: .95rem; margin-bottom: .8rem; outline: none; transition: border-color .15s; }
    input[type=password]:focus { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
    input[type=password]::placeholder { color: var(--text-muted); }
    button[type=submit] { width: 100%; padding: .75rem; border: none; border-radius: var(--radius-md); background: var(--accent); color: var(--bg-deep); font-family: var(--font-sans); font-size: .95rem; font-weight: 700; cursor: pointer; transition: all .15s; }
    button[type=submit]:hover { background: #ffc060; box-shadow: 0 4px 16px rgba(240,160,48,.25); }
    button[type=submit]:active { transform: scale(.98); }
    </style>
</head>
<body>
<div class="page">
    <div class="card">
        <div class="card-icon">&#x1F512;</div>
        <h2>Accès protégé</h2>
        <p class="filename">{$nameHtml}</p>
        {$erreurHtml}
        <form method="POST">
            <input type="password" name="password" placeholder="Mot de passe" autofocus required>
            <button type="submit">Accéder</button>
        </form>
    </div>
</div>
</body>
</html>
HTML;
}


/**
 * Affiche la page du player video/audio
 */
function afficher_player(string $token, string $shareName, string $subPath, string $mediaType, string $basePath = ''): void {
    $baseUrl = '/dl/' . htmlspecialchars($token);
    $fileName = $subPath ? basename($subPath) : $shareName;
    $fileNameHtml = htmlspecialchars($fileName);

    // Base des URLs avec le sous-chemin
    $pParam = $subPath ? 'p=' . rawurlencode($subPath) . '&amp;' : '';
    $pParamJs = $subPath ? 'p=' . rawurlencode($subPath) . '&' : '';
    $pParamJsEnc = json_encode($pParamJs, JSON_HEX_TAG | JSON_HEX_APOS);
    $baseUrlJs = json_encode($baseUrl, JSON_HEX_TAG | JSON_HEX_APOS);

    $dlUrl = $subPath
        ? $baseUrl . '?p=' . rawurlencode($subPath)
        : $baseUrl;

    $isVideo = $mediaType === 'video' ? 'true' : 'false';

    // URL retour vers le listing parent
    if ($subPath && str_contains($subPath, '/')) {
        $backUrl = $baseUrl . '?p=' . rawurlencode(dirname($subPath));
    } elseif ($subPath) {
        $backUrl = $baseUrl;
    } else {
        $backUrl = null;
    }

    // ── Épisodes voisins (prev/next) ────────────────────────────────────────
    $prevFile = null;
    $nextFile = null;
    if ($subPath && $basePath && $mediaType === 'video') {
        $parentSub = dirname($subPath);
        $parentDir = ($parentSub === '.') ? $basePath : $basePath . '/' . $parentSub;
        // Un dossier "films" n'a pas d'épisode suivant, même s'il contient plusieurs vidéos.
        $navFolderType = get_folder_type(get_db(), realpath($parentDir) ?: $parentDir);
        if ($navFolderType !== 'movies') {
            $nav = computeEpisodeNav($subPath, $basePath, $baseUrl);
            $prevFile = $nav['prev'];
            $nextFile = $nav['next'];
        }
    }
    $episodeNavJson = json_encode(['prev' => $prevFile, 'next' => $nextFile], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
    if ($prevFile || $nextFile) {
        stream_log('EPISODE NAV | ' . basename($subPath) . ' | prev=' . ($prevFile ? $prevFile['name'] : 'none') . ' next=' . ($nextFile ? $nextFile['name'] : 'none'));
    }

    $tag = $mediaType === 'video' ? 'video' : 'audio';
    $homeHtml = back_link_html('player-btn');
    $controlsAttr = $mediaType === 'audio' ? 'controls' : '';
    $backHtml = $backUrl
        ? '<a class="player-btn" href="' . $backUrl . '"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 19l-7-7 7-7"/></svg> Retour</a>'
        : '';

    // Boutons épisode prev/next
    $prevBtnHtml = $prevFile
        ? '<a class="player-btn player-nav-btn ep-prev" href="' . htmlspecialchars($prevFile['url']) . '" title="' . htmlspecialchars($prevFile['name']) . '"><svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M6 6h2v12H6zm3.5 6l8.5 6V6z"/></svg></a>'
        : '';
    $nextBtnHtml = $nextFile
        ? '<a class="player-btn player-nav-btn ep-next" href="' . htmlspecialchars($nextFile['url']) . '" title="' . htmlspecialchars($nextFile['name']) . '"><svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M16 18h2V6h-2zM6 18l8.5-6L6 6z"/></svg></a>'
        : '';

    // Watch history : disponible uniquement si l'user est connecté
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $watchUser = $_SESSION['sharebox_user'] ?? null;
    $watchPath = $watchUser ? ($subPath ? $basePath . '/' . $subPath : $basePath) : null;
    $watchCsrf = $watchUser ? ($_SESSION['csrf_token'] ?? null) : null;
    $watchPathJs = $watchPath ? json_encode($watchPath) : 'null';
    $watchCsrfJs = $watchCsrf ? json_encode($watchCsrf) : 'null';

    // Hauteur source : sert au player à prévenir avant un transcode UHD.
    // La clé du cache ffprobe est le realpath (cf. $resolvedPath dans le routeur).
    $sourceHeight = 0;
    if ($mediaType === 'video' && $basePath) {
        $probePath = $subPath ? $basePath . '/' . $subPath : $basePath;
        $probe = probe_cache_data(get_db(), realpath($probePath) ?: $probePath);
        $sourceHeight = (int)($probe['videoHeight'] ?? 0);
    }
    $uhdMinHeight = STREAM_UHD_MIN_HEIGHT;
    $dlUrlJs = json_encode($dlUrl, JSON_HEX_TAG | JSON_HEX_APOS);

    $remuxMode = json_encode(remux_mode());
    $remuxMaxKbps = (int)STREAM_REMUX_MAX_KBPS;
    $jsMtime = filemtime(__DIR__ . '/player.js');
    $cssMtime = filemtime(__DIR__ . '/player.css');
    header('Cache-Control: no-store');

    echo <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0c0e14">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="manifest" href="/share/manifest.json">
    <link rel="icon" type="image/svg+xml" href="/share/favicon.svg">
    <title>{$fileNameHtml}</title>
    <link rel="stylesheet" href="/share/player.css?v={$cssMtime}">
</head>
<body>
<div class="page">
    <div class="player-toolbar">
        {$homeHtml}
        {$backHtml}
        {$prevBtnHtml}
        <span class="player-name" title="{$fileNameHtml}">{$fileNameHtml}</span>
        {$nextBtnHtml}
        <a class="player-btn accent" id="dl-btn" href="{$dlUrl}"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg><span> Télécharger</span></a>
    </div>
    <div class="player-card">
        <div class="fs-title" id="fs-title">{$prevBtnHtml}<span class="fs-title-text">{$fileNameHtml}</span>{$nextBtnHtml}</div>
        <div class="player-video-wrap">
            <{$tag} id="player" {$controlsAttr} autoplay playsinline webkit-playsinline preload="none"></{$tag}>
            <div class="player-hint" id="hint"><span class="player-hint-text">Chargement...</span></div>
            <div id="video-click-area" style="position:absolute;top:0;right:0;bottom:0;left:0;z-index:6;cursor:pointer;outline:none;-webkit-tap-highlight-color:transparent;user-select:none"></div>
            <div id="play-icon-overlay" class="play-icon-overlay"></div>
            <div id="vol-osd"></div>
        </div>
        <div class="player-controls">
            <div class="seek-time" id="seek-time" style="display:none">
                <span class="current" id="time-current">0:00</span>
                <span class="sep">/</span>
                <span id="time-total">0:00</span>
            </div>
            <div class="seek-bar" id="seek-bar" style="display:none">
                <div class="seek-track"></div>
                <div class="seek-buffered" id="seek-buffered"></div>
                <div class="seek-fill" id="seek-fill"></div>
                <div class="seek-thumb" id="seek-thumb"></div>
                <div class="seek-tooltip" id="seek-tooltip"></div>
            </div>
            <div class="ctrl-row" id="ctrl-row" style="display:none">
                <button class="ctrl-play" id="play-btn" title="Lecture / Pause">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="currentColor"><polygon points="5 3 19 12 5 21 5 3"/></svg>
                </button>
                <div class="ctrl-spacer"></div>
                <div class="vol-wrap">
                    <button class="ctrl-mute" id="mute-btn" title="Muet / Son">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>
                    </button>
                    <input type="range" id="vol-slider" class="vol-slider" min="0" max="1" step="0.05" value="1" title="Volume">
                </div>
                <button class="ctrl-mute" id="speed-btn" title="Vitesse de lecture" style="font-size:.7rem;font-weight:700;font-family:var(--font-mono);width:auto;padding:0 .45rem;border-radius:20px;">1×</button>
                <button class="ctrl-mute" id="zoom-btn" title="Zoom (Fit/Fill/Stretch)">
                    <svg width="14" height="14" viewBox="0 0 16 16" fill="currentColor"><path d="M6.5 12a5.5 5.5 0 1 0 0-11 5.5 5.5 0 0 0 0 11zM13 6.5a6.5 6.5 0 1 1-13 0 6.5 6.5 0 0 1 13 0z"/><path d="M10.344 11.742c.03.04.062.078.098.115l3.85 3.85a1 1 0 0 0 1.415-1.414l-3.85-3.85a1.007 1.007 0 0 0-.115-.1 6.538 6.538 0 0 1-1.398 1.4z"/><path fill-rule="evenodd" d="M6.5 3a.5.5 0 0 1 .5.5V6h2.5a.5.5 0 0 1 0 1H7v2.5a.5.5 0 0 1-1 0V7H3.5a.5.5 0 0 1 0-1H6V3.5a.5.5 0 0 1 .5-.5z"/></svg>
                </button>
                <button class="ctrl-mute" id="pip-btn" title="Picture-in-Picture" style="display:none">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2"/><rect x="12" y="9" width="8" height="6" rx="1" fill="currentColor" opacity=".3"/></svg>
                </button>
                <button class="ctrl-mute" id="fs-btn" title="Plein écran">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/></svg>
                </button>
            </div>
            <div class="track-bar" id="track-bar" style="display:none"></div>
        </div>
    </div>
</div>
<script>
var PLAYER_CONFIG = {
    remuxMode: {$remuxMode},
    remuxMaxKbps: {$remuxMaxKbps},
    isVideo: {$isVideo},
    baseUrl: {$baseUrlJs},
    pp: {$pParamJsEnc},
    episodeNav: {$episodeNavJson},
    watchPath: {$watchPathJs},
    watchCsrf: {$watchCsrfJs},
    sourceHeight: {$sourceHeight},
    uhdMinHeight: {$uhdMinHeight},
    dlUrl: {$dlUrlJs}
};
</script>
<script src="/share/player.js?v={$jsMtime}"></script>
</body>
</html>
HTML;
}

/**
 * Affiche une page d'erreur
 */
/**
 * Affiche les résultats d'une recherche sur disque dans le dossier partagé
 */
function afficher_search_results(string $basePath, string $token, string $shareName, string $query, string $subPath): void {
    $cardColors = ['#c06020','#2a7a5a','#4a5a8a','#8a4a6a','#5a7a3a','#7a5a2a','#3a6a7a','#6a3a5a'];
    $css = css_public();
    $shareNameHtml = htmlspecialchars($shareName);
    $backLinkHtml = back_link_html();
    $queryHtml = htmlspecialchars($query);
    $baseUrl = '/dl/' . htmlspecialchars($token);
    $baseUrlJs = json_encode($baseUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    $subPathJs = json_encode($subPath, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    $backUrl = $subPath ? $baseUrl . '?p=' . rawurlencode($subPath) : $baseUrl;

    // Recherche disque — dossiers d'abord, puis fichiers
    $words = array_values(array_filter(array_map('trim', explode(' ', $query))));
    if (count($words) > 10) $words = array_slice($words, 0, 10);
    $iname = implode(' ', array_map(fn($w) => '-iname ' . escapeshellarg("*{$w}*"), $words));
    $searchRoot = rtrim($basePath, '/');

    // -prune skips dot entries and HIDDEN_DIRS below the root without testing the root itself (a link may sit on a deep dot folder).
    $prune    = sensitive_find_prune();
    $cmdDirs  = "timeout 10 find " . escapeshellarg($searchRoot) . " -mindepth 1 -maxdepth 8 $prune -type d $iname " . SENSITIVE_FIND_EXCLUDES . " -print 2>/dev/null | head -80";
    $cmdFiles = "timeout 10 find " . escapeshellarg($searchRoot) . " -mindepth 1 -maxdepth 8 $prune ! -type d $iname ! -name '*.meta' " . SENSITIVE_FIND_EXCLUDES . " -print 2>/dev/null | head -50";

    // find prunes dot entries and HIDDEN_DIRS by name; is_sensitive_path() stays the authority (links to hidden targets, every other rule).
    $visible   = fn(string $p): bool => !is_sensitive_path($p) && !is_sensitive_path(realpath($p));
    $dirLines  = array_filter(array_filter(array_map('trim', explode("\n", shell_exec($cmdDirs)  ?? ''))), $visible);
    $fileLines = array_filter(array_filter(array_map('trim', explode("\n", shell_exec($cmdFiles) ?? ''))), $visible);

    // Posters en batch depuis la DB
    $db = get_db();
    $allDirPaths = array_values($dirLines);
    $posterMap = [];
    if (!empty($allDirPaths)) {
        $phs = implode(',', array_fill(0, count($allDirPaths), '?'));
        $stmt = $db->prepare("SELECT path, poster_url, overview, tmdb_rating FROM folder_posters WHERE path IN ($phs) AND poster_url IS NOT NULL AND poster_url != ''");
        $stmt->execute($allDirPaths);
        foreach ($stmt->fetchAll() as $row) {
            $posterMap[$row['path']] = $row;
        }
    }

    $baseLen = strlen($searchRoot) + 1;
    $totalFound = count($dirLines) + count($fileLines);

    echo <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0c0e14">
    <link rel="manifest" href="/share/manifest.json">
    <link rel="icon" type="image/svg+xml" href="/share/favicon.svg">
    <title>Recherche : {$queryHtml} — {$shareNameHtml}</title>
    <style>{$css}
@keyframes fadeUp { from{opacity:0;transform:translateY(6px)} to{opacity:1;transform:none} }
.page { position:relative; z-index:1; max-width:1100px; margin:0 auto; padding:2rem 1.25rem 4rem; }
.header { display:flex; align-items:center; gap:.7rem; margin-bottom:1rem; padding-bottom:1rem; border-bottom:1px solid var(--border); }
.header-icon { width:36px; height:36px; background:var(--accent-soft); border-radius:var(--radius-md); display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.header-title { font-size:1.1rem; font-weight:700; color:#fff; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.header-back { margin-left:auto; flex-shrink:0; color:var(--text-secondary); font-size:.8rem; text-decoration:none; padding:.3rem .6rem; border:1px solid var(--border); border-radius:var(--radius-sm); }
.header-back:hover { color:var(--accent); border-color:var(--accent); }
.toolbar { display:flex; align-items:center; gap:.4rem; margin-bottom:.9rem; flex-wrap:wrap; }
.toolbar-info { color:var(--text-muted); font-size:.79rem; margin-right:auto; }
.search-box { padding:.3rem .65rem; border:1px solid var(--border); border-radius:var(--radius-sm); background:rgba(255,255,255,.03); color:var(--text-primary); font-family:var(--font-sans); font-size:.8rem; outline:none; transition:border-color .15s; width:200px; }
.search-box:focus { border-color:var(--accent); box-shadow:0 0 0 2px var(--accent-soft); }
.search-box::placeholder { color:var(--text-muted); }
.btn-search-go { display:inline-flex; align-items:center; gap:.3rem; padding:.28rem .65rem; border:none; border-radius:var(--radius-sm); background:var(--accent); color:var(--bg-deep); font-family:var(--font-sans); font-size:.78rem; font-weight:700; cursor:pointer; transition:background .15s; white-space:nowrap; }
.btn-search-go:hover { background:#ffc060; }
.btn-zip { display:inline-flex; align-items:center; gap:.35rem; padding:.38rem .85rem; border:none; border-radius:var(--radius-sm); background:var(--accent); color:var(--bg-deep); font-family:var(--font-sans); font-size:.82rem; font-weight:700; cursor:pointer; text-decoration:none; transition:all .15s; white-space:nowrap; }
.btn-zip:hover { background:#ffc060; }
.search-back { display:inline-flex; align-items:center; gap:.35rem; font-size:.82rem; color:var(--accent); text-decoration:none; margin-bottom:.9rem; }
.search-back:hover { color:#ffc060; }
.grid-wrap { display:grid; grid-template-columns:repeat(auto-fill,minmax(var(--card-size,160px),1fr)); gap:.75rem; margin-bottom:1.5rem; --card-size:160px; }
.grid-card { position:relative; border-radius:var(--radius-md); overflow:hidden; aspect-ratio:2/3; border:1px solid rgba(255,255,255,.06); cursor:pointer; text-decoration:none; color:inherit; display:flex; flex-direction:column; transition:transform .2s,box-shadow .2s,border-color .2s; animation:fadeUp .22s ease both; }
.grid-card:hover { transform:translateY(-4px) scale(1.02); box-shadow:0 12px 32px rgba(0,0,0,.5); border-color:rgba(240,160,48,.2); will-change:transform; }
.grid-card-bg { position:absolute; inset:0; background-size:cover; background-position:center top; background-repeat:no-repeat; transition:opacity .3s; }
.grid-card-bg::after { content:''; position:absolute; inset:0; background:linear-gradient(to bottom, transparent 40%, rgba(6,8,14,.95) 100%); }
.grid-card-letter { position:absolute; inset:0; display:flex; align-items:center; justify-content:center; font-size:3.5rem; font-weight:800; color:rgba(255,255,255,.15); }
.grid-card-label { position:absolute; bottom:0; left:0; right:0; padding:.5rem .55rem .55rem; z-index:2; }
.grid-card-title { font-size:.78rem; font-weight:600; color:#fff; line-height:1.3; overflow:hidden; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; text-shadow:0 1px 4px rgba(0,0,0,.8); }
.grid-card-path { font-size:.66rem; color:rgba(255,255,255,.38); margin-top:.2rem; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.grid-card.has-poster .grid-card-bg { background-color:transparent; }
.grid-card.has-poster .grid-card-letter { display:none; }
.grid-card-rating { position:absolute; top:.5rem; left:.5rem; background:rgba(0,0,0,.65); backdrop-filter:blur(4px); border-radius:4px; padding:.15rem .4rem; font-size:.7rem; font-weight:700; color:#f0c040; z-index:5; pointer-events:none; }
.files-label { font-size:.8rem; color:var(--text-muted); margin:.5rem 0 .5rem; font-weight:600; }
.panel { background:rgba(26,29,40,.65); border:1px solid rgba(255,255,255,.07); border-radius:var(--radius-lg); backdrop-filter:blur(12px); overflow:hidden; }
.row { display:flex; align-items:center; min-height:44px; padding:.4rem .9rem; border-bottom:1px solid var(--border); text-decoration:none; color:var(--text-primary); animation:fadeUp .18s ease both; }
.row:last-child { border-bottom:none; }
.row:hover { background:rgba(255,255,255,.022); }
.row-icon { width:28px; height:28px; border-radius:6px; display:flex; align-items:center; justify-content:center; margin-right:.65rem; flex-shrink:0; }
.row-icon.vid { background:rgba(102,187,106,.1); } .row-icon.aud { background:rgba(171,71,188,.12); }
.row-icon.img { background:rgba(38,198,218,.1); } .row-icon.arc { background:rgba(239,83,80,.1); }
.row-icon.file { background:rgba(66,165,245,.08); }
.row-name { flex:1; min-width:0; font-size:.85rem; }
.row-path { font-size:.72rem; color:var(--text-muted); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.row-size { font-size:.75rem; color:var(--text-muted); margin-left:.8rem; white-space:nowrap; flex-shrink:0; }
    </style>
</head>
<body>
<div class="page">
    <div class="header">
        <div class="header-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></div>
        <div class="header-title">{$shareNameHtml}</div>
        {$backLinkHtml}
    </div>
    <a class="search-back" href="{$backUrl}">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
        Retour
    </a>
    <div class="toolbar">
        <span class="toolbar-info">{$totalFound} résultat(s) pour &ldquo;{$queryHtml}&rdquo;</span>
        <input class="search-box" id="main-search" type="text" placeholder="Nouvelle recherche…" value="{$queryHtml}"
               onkeydown="if(event.key==='Enter'){event.preventDefault();doSearch();}">
        <button class="btn-search-go" onclick="doSearch()" title="Rechercher">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        </button>
        <script>function doSearch(){var q=document.getElementById('main-search').value.trim();if(!q)return;var u={$baseUrlJs}+'?q='+encodeURIComponent(q);var p={$subPathJs};if(p)u+='&p='+encodeURIComponent(p);window.location=u;}</script>
    </div>
HTML;

    // ── Grille de dossiers ──
    if (!empty($dirLines)) {
        echo '<div class="grid-wrap">';
        foreach (array_values($dirLines) as $idx => $path) {
            $name     = basename($path);
            $relPath  = substr($path, $baseLen);
            $folderUrl = $baseUrl . '?p=' . rawurlencode($relPath);
            $nameHtml = htmlspecialchars($name);
            $pathHtml = htmlspecialchars(dirname($relPath) === '.' ? '' : dirname($relPath));
            $color    = $cardColors[$idx % count($cardColors)];
            $letter   = mb_strtoupper(mb_substr($name, 0, 1));
            $poster   = $posterMap[$path] ?? null;
            $bgStyle  = $poster ? ' style="background-image:url(' . htmlspecialchars($poster['poster_url'], ENT_QUOTES) . ')"' : '';
            $hasPoster = $poster ? ' has-poster' : '';
            $rating   = isset($poster['tmdb_rating']) && $poster['tmdb_rating'] >= 1
                ? '<div class="grid-card-rating">&#9733; ' . number_format((float)$poster['tmdb_rating'], 1) . '</div>'
                : '';
            $pathLabel = $pathHtml ? '<div class="grid-card-path">' . $pathHtml . '</div>' : '';
            echo '<a class="grid-card' . $hasPoster . '" href="' . $folderUrl . '" style="background:' . $color . '">';
            echo '<div class="grid-card-bg"' . $bgStyle . '><div class="grid-card-letter">' . htmlspecialchars($letter) . '</div></div>';
            echo $rating;
            echo '<div class="grid-card-label"><div class="grid-card-title">' . $nameHtml . '</div>' . $pathLabel . '</div>';
            echo '</a>';
        }
        echo '</div>';
    }

    // ── Fichiers : grille avec posters si disponibles, sinon liste ──
    if (!empty($fileLines)) {
        // Fetch posters pour les fichiers
        $filePosterMap = [];
        if (!empty($fileLines)) {
            $phs = implode(',', array_fill(0, count($fileLines), '?'));
            $stmt = $db->prepare("SELECT path, poster_url, tmdb_rating FROM folder_posters WHERE path IN ($phs) AND poster_url IS NOT NULL AND poster_url != ''");
            $stmt->execute(array_values($fileLines));
            foreach ($stmt->fetchAll() as $row) $filePosterMap[$row['path']] = $row;
        }

        // Séparer fichiers avec poster (grille) et sans poster (liste)
        $videoExts = ['mkv','mp4','avi','mov','wmv','m4v','ts'];
        $gridFiles = [];
        $listFiles = [];
        foreach ($fileLines as $path) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (isset($filePosterMap[$path]) && in_array($ext, $videoExts)) {
                $gridFiles[] = $path;
            } else {
                $listFiles[] = $path;
            }
        }

        // Grille de fichiers avec posters
        if (!empty($gridFiles)) {
            echo '<div class="files-label">Fichiers</div>';
            echo '<div class="grid-wrap">';
            foreach (array_values($gridFiles) as $idx => $path) {
                $name     = basename($path);
                $relPath  = substr($path, $baseLen);
                $fileUrl  = $baseUrl . '?p=' . rawurlencode($relPath);
                $nameHtml = pathinfo($name, PATHINFO_FILENAME);
                $nameHtml = htmlspecialchars($nameHtml);
                $parentRel = dirname($relPath);
                $pathHtml = htmlspecialchars($parentRel === '.' ? '' : $parentRel);
                $color    = $cardColors[($idx + count($dirLines)) % count($cardColors)];
                $letter   = mb_strtoupper(mb_substr($name, 0, 1));
                $poster   = $filePosterMap[$path];
                $bgStyle  = ' style="background-image:url(' . htmlspecialchars($poster['poster_url'], ENT_QUOTES) . ')"';
                $rating   = isset($poster['tmdb_rating']) && $poster['tmdb_rating'] >= 1
                    ? '<div class="grid-card-rating">&#9733; ' . number_format((float)$poster['tmdb_rating'], 1) . '</div>'
                    : '';
                $pathLabel = $pathHtml ? '<div class="grid-card-path">' . $pathHtml . '</div>' : '';
                echo '<a class="grid-card has-poster" href="' . $fileUrl . '" style="background:' . $color . '">';
                echo '<div class="grid-card-bg"' . $bgStyle . '><div class="grid-card-letter">' . htmlspecialchars($letter) . '</div></div>';
                echo $rating;
                echo '<div class="grid-card-label"><div class="grid-card-title">' . $nameHtml . '</div>' . $pathLabel . '</div>';
                echo '</a>';
            }
            echo '</div>';
        }

        // Liste classique pour les fichiers sans poster
        if (!empty($listFiles)) {
            if (empty($gridFiles)) echo '<div class="files-label">Fichiers</div>';
            echo '<div class="panel">';
            foreach ($listFiles as $path) {
                $name    = basename($path);
                $relPath = substr($path, $baseLen);
                $fileUrl = $baseUrl . '?p=' . rawurlencode($relPath);
                $ext     = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $sizeRaw = @filesize($path);
                $sizeStr = '';
                if ($sizeRaw !== false) {
                    if ($sizeRaw >= 1073741824) $sizeStr = round($sizeRaw/1073741824,1).' GB';
                    elseif ($sizeRaw >= 1048576) $sizeStr = round($sizeRaw/1048576,1).' MB';
                    elseif ($sizeRaw >= 1024) $sizeStr = round($sizeRaw/1024).' KB';
                    else $sizeStr = $sizeRaw.' B';
                }
                $parentRel = dirname($relPath);
                $parentPath = htmlspecialchars($parentRel === '.' ? '' : $parentRel);
                $iconType = match(true) {
                    in_array($ext, ['mkv','mp4','avi','mov','wmv','m4v','ts','iso']) => 'vid',
                    in_array($ext, ['mp3','flac','aac','ogg','wav','m4a'])           => 'aud',
                    in_array($ext, ['jpg','jpeg','png','gif','webp','svg'])           => 'img',
                    in_array($ext, ['zip','rar','7z','tar','gz'])                    => 'arc',
                    default => 'file',
                };
                $svgIcon = match($iconType) {
                    'vid'  => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:var(--green)"><rect x="2" y="4" width="20" height="16" rx="2"/><polygon points="10 9 15 12 10 15 10 9" fill="currentColor" stroke="none"/></svg>',
                    'aud'  => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:#ab47bc"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>',
                    default => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="color:var(--blue)"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>',
                };
                echo '<a class="row" href="' . $fileUrl . '">';
                echo '<div class="row-icon ' . $iconType . '">' . $svgIcon . '</div>';
                echo '<div class="row-name"><div>' . htmlspecialchars($name) . '</div>'
                   . ($parentPath ? '<div class="row-path">' . $parentPath . '</div>' : '') . '</div>';
                if ($sizeStr) echo '<span class="row-size">' . $sizeStr . '</span>';
                echo '</a>';
            }
            echo '</div>';
        }
    }

    if (empty($dirLines) && empty($fileLines)) {
        echo '<div style="color:var(--text-muted);text-align:center;padding:3rem 0">Aucun résultat</div>';
    }

    echo '</div></body></html>';
}

/** Link to the folder the visitor can fall back to; null at the link root. */
function lien_retour(string $token, string $subPath, bool $parent): ?string {
    $subPath = trim($subPath, '/');
    if ($subPath === '') return null;
    $parentPath = (!$parent || str_contains($subPath, '..')) ? '' : dirname($subPath);
    return '/dl/' . rawurlencode($token) . ($parentPath !== '' && $parentPath !== '.' ? '?p=' . rawurlencode($parentPath) : '');
}

function afficher_erreur(string $titre, string $message, ?string $retour = null): void {
    $titreHtml = htmlspecialchars($titre);
    $messageHtml = htmlspecialchars($message);
    $retourHtml = htmlspecialchars($retour ?? '/');
    $historyAttr = $retour === null ? ' onclick="if(document.referrer&&history.length>1){history.back();return false}"' : '';
    $css = css_public();

    echo <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0c0e14">
    <link rel="manifest" href="/share/manifest.json">
    <link rel="icon" type="image/svg+xml" href="/share/favicon.svg">
    <title>{$titreHtml}</title>
    <style>{$css}
    .page { position: relative; z-index: 1; display: flex; justify-content: center; align-items: center; min-height: 100vh; padding: 1.5rem; }
    .card { background: rgba(26,29,40,.85); border: 1px solid rgba(255,255,255,.08); border-radius: var(--radius-lg); backdrop-filter: blur(16px); padding: 2.5rem 2rem; max-width: 380px; width: 100%; text-align: center; }
    .card-icon { width: 56px; height: 56px; background: rgba(239,83,80,.1); border-radius: var(--radius-md); display: flex; align-items: center; justify-content: center; margin: 0 auto 1.2rem; font-size: 1.6rem; }
    .card h2 { font-size: 1.2rem; font-weight: 700; margin-bottom: .5rem; color: var(--red); }
    .card p { color: var(--text-secondary); font-size: .9rem; line-height: 1.5; }
    .card-icon svg { width: 28px; height: 28px; color: var(--red); }
    .btn-back { display: inline-flex; align-items: center; gap: .4rem; margin-top: 1.5rem; padding: .55rem 1.1rem; border: 1px solid rgba(255,255,255,.12); border-radius: var(--radius-md); color: var(--text-secondary); font-size: .85rem; text-decoration: none; }
    .btn-back:hover, .btn-back:focus-visible { color: #fff; border-color: rgba(255,255,255,.3); }
    </style>
</head>
<body>
<div class="page">
    <div class="card">
        <div class="card-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z"/><path d="M12 9v4M12 17h.01"/></svg></div>
        <h2>{$titreHtml}</h2>
        <p>{$messageHtml}</p>
        <a class="btn-back" href="{$retourHtml}"{$historyAttr}>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
            Retour
        </a>
    </div>
</div>
</body>
</html>
HTML;
}
