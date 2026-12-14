<?php
$mime = get_stream_mime(strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION)));
if ($mime && str_starts_with($mime, 'video/')) {
    $quality = isset($_GET['quality']) ? (int)$_GET['quality'] : 720;
    $quality = validateQuality($quality);
    $filterMode = isset($_GET['filter']) ? $_GET['filter'] : 'none';
    $filterMode = validateFilterMode($filterMode);
    // Auto-détection HDR si aucun filtre spécifié
    if ($filterMode === 'none' && isHDRFile($db, $resolvedPath)) {
        $filterMode = 'hdr';
    }
    $burnSub = validateBurnSub(isset($_GET['burnSub']) ? (int)$_GET['burnSub'] : -1, getSubtitleCount($db, $resolvedPath));
    $logFile = ffmpeg_log_path();

    // Dossier cache unique par fichier+qualité+audio+burnSub+startSec+filterMode
    // Hors de /tmp pour éviter la race condition avec systemd-tmpfiles qui supprime pendant ffmpeg
    $hlsKey = md5($resolvedPath . '|' . filemtime($resolvedPath) . '|' . $quality . '|' . $audioTrack . '|' . $burnSub . '|' . $startSec . '|' . $filterMode);
    $hlsDir = (defined('STREAM_LOG') && STREAM_LOG ? dirname(STREAM_LOG) : sys_get_temp_dir()) . '/hls_cache/hls_' . $hlsKey;
    $m3u8   = $hlsDir . '/stream.m3u8';
    $pidFile = $hlsDir . '/ffmpeg.pid';

    // Servir un segment TS existant
    if (isset($_GET['seg'])) {
        $segName = basename($_GET['seg']);
        if (!preg_match('/^seg\d+\.ts$/', $segName)) { http_response_code(400); exit; }
        $segPath = $hlsDir . '/' . $segName;
        // Attendre que le segment soit prêt (max 5s)
        // Note : connection_aborted() est inefficace ici (pas d'output envoyé avant les headers).
        // Le timeout 5s (50 × 100ms) est le vrai filet de sécurité.
        for ($w = 0; $w < 50 && !file_exists($segPath); $w++) {
            usleep(100000);
        }
        if (!file_exists($segPath)) { http_response_code(404); exit; }
        // Attendre que ffmpeg ait fini d'écrire le segment (taille stable 3× consécutives = 150ms)
        $prevSize = 0;
        $stableCount = 0;
        for ($w = 0; $w < 30; $w++) {
            clearstatcache(true, $segPath);
            $curSize = filesize($segPath);
            if ($curSize > 0 && $curSize === $prevSize) {
                if (++$stableCount >= 3) break;
            } else {
                $stableCount = 0;
            }
            $prevSize = $curSize;
            usleep(50000);
        }
        clearstatcache(true, $segPath);
        header('Content-Type: video/mp2t');
        header('Content-Length: ' . filesize($segPath));
        header('Cache-Control: no-cache');
        // Marquer activité pour le cleanup
        touch($hlsDir . '/.active');
        readfile($segPath);
        exit;
    }

    // A HEAD would start a detached ffmpeg (and take the UHD slot) for a playlist nobody reads.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        header('Content-Type: application/vnd.apple.mpegurl');
        exit;
    }

    // Lancer ffmpeg HLS si pas déjà actif
    // flock protège contre les requêtes concurrentes qui lanceraient deux ffmpeg
    $createdHlsDir = !is_dir($hlsDir);
    if ($createdHlsDir) mkdir($hlsDir, 0755, true);
    $startupLock = fopen($hlsDir . '/.startup.lock', 'c');
    // A request refused before it starts ffmpeg (UHD busy, no slot) must not leave its empty directory in the cache.
    register_shutdown_function(function () use (&$createdHlsDir, $hlsDir, $pidFile) {
        if ($createdHlsDir && !is_file($pidFile)) {
            @unlink($hlsDir . '/.startup.lock');
            @rmdir($hlsDir);
        }
    });
    if ($startupLock) {
        flock($startupLock, LOCK_EX);
        // The refused request that held the lock before us removed the directory with it (and another request may have
        // created it again): what we hold must be the file the path names now, else lock again.
        for ($relock = 0; $startupLock && $relock < 50; $relock++) {
            clearstatcache(true); // PHP < 8.3 would answer from a cache that still sees the removed directory
            $held = fstat($startupLock);
            $current = @stat($hlsDir . '/.startup.lock');
            if ($current !== false && $current['ino'] === $held['ino'] && $current['dev'] === $held['dev']) break;
            fclose($startupLock);
            if (!is_dir($hlsDir) && @mkdir($hlsDir, 0755, true)) $createdHlsDir = true;
            $startupLock = fopen($hlsDir . '/.startup.lock', 'c');
            if ($startupLock) flock($startupLock, LOCK_EX);
        }
        if ($relock === 50) { // never settled: go on as if the lock could not be taken
            if ($startupLock) fclose($startupLock);
            $startupLock = false;
        }
    }
    if (!$startupLock) {
        stream_log('HLS WARNING: startup lock failed for ' . basename($hlsDir));
    }

    $needStart = true;
    if (is_file($pidFile)) {
        $pid = (int)file_get_contents($pidFile);
        if ($pid > 0 && file_exists('/proc/' . $pid)) {
            $needStart = false;
        } else {
            // ffmpeg mort — nettoyer les segments périmés
            array_map('unlink', glob($hlsDir . '/seg*.ts') ?: []);
        }
    } elseif (is_dir($hlsDir) && !is_file($pidFile)) {
        // Dossier zombie (pas de PID file) — nettoyer
        // Note : GLOB_BRACE n'existe pas sur Alpine/musl libc, donc on combine deux
        // appels glob (visibles + cachés) au lieu d'utiliser '{*,.*}' avec GLOB_BRACE.
        $visibleFiles = glob($hlsDir . '/*') ?: [];
        $hiddenFiles  = glob($hlsDir . '/.*') ?: [];
        $zombieFiles  = array_merge($visibleFiles, $hiddenFiles);
        $zombieFiles = array_filter($zombieFiles, fn($f) => !in_array(basename($f), ['.', '..', '.startup.lock']));
        array_map('unlink', $zombieFiles);
    }

    if ($needStart) {
        // Supprimer les anciens segments si relance
        array_map('unlink', glob($hlsDir . '/seg*.ts') ?: []);
        if (file_exists($m3u8)) unlink($m3u8);

        $hwEncoder = detect_hw_encoder();
        $fc = buildFilterGraph($quality, $audioTrack, $burnSub, $filterMode, $hwEncoder);

        // Même plafond UHD que le transcode direct : Safari iOS passe par HLS et
        // lancerait sinon un second décodage 2160p en parallèle.
        $uhdHolder = uhdHolderId();
        $uhdFp = null;
        if (isUHDFile($db, $resolvedPath)) {
            $uhdFp = acquireUHDSlot($uhdHolder);
            if ($uhdFp === null) {
                stream_log('HLS refused | UHD slot busy | ' . basename($resolvedPath));
                http_response_code(503);
                header('Content-Type: application/json');
                echo json_encode(['error' => 'uhd_busy']);
                exit;
            }
        }

        [$slotFp, $queued] = acquireStreamSlot();
        if ($queued) stream_log('HLS queued | ' . basename($resolvedPath));
        stream_log('HLS start | quality=' . $quality . 'p audio=' . $audioTrack . ' start=' . $startSec . ' hw=' . $hwEncoder . ' | ' . basename($resolvedPath));

        warmFileCache($resolvedPath);

        $threadCaps = ffmpegThreadCaps($uhdFp !== null || $filterMode === 'hdr');
        $buildHlsCmd = function(string $enc) use ($resolvedPath, $seekArgBefore, $burnSub, $filterMode, $quality, $audioTrack, $hlsDir, $m3u8, $logFile, $threadCaps): string {
            $fc = buildFilterGraph($quality, $audioTrack, $burnSub, $filterMode, $enc);
            return buildFfmpegInputArgs($resolvedPath, $seekArgBefore, $enc, $threadCaps)
                . ' -filter_complex ' . $fc . ' -map "[v]" -map "[a]" -dn'
                . buildFfmpegCodecArgs(96, $filterMode === 'hdr', true, $enc)
                . ' -f hls -hls_time 4 -hls_list_size 0 -hls_playlist_type event'
                . ' -hls_segment_filename ' . escapeshellarg($hlsDir . '/seg%d.ts')
                . ' -hls_flags append_list'
                . ' ' . escapeshellarg($m3u8)
                . ' -loglevel error 2>>' . escapeshellarg($logFile);
        };

        $ffmpegCmd = $buildHlsCmd($hwEncoder);

        // Lancer ffmpeg en arrière-plan via setsid (survit au kill du process PHP)
        // exec() avec & retourne le PID réel du processus (pas du shell wrapper comme shell_exec)
        $pid = trim(shell_exec('setsid sh -c ' . escapeshellarg('exec ' . $ffmpegCmd) . ' > /dev/null & echo $!'));

        // Fallback software si le GPU échoue immédiatement (device absent, format non supporté…)
        if ($hwEncoder !== 'none') {
            sleep(1);
            clearstatcache(true, '/proc/' . (int)$pid);
            if ((int)$pid <= 0 || !file_exists('/proc/' . (int)$pid)) {
                stream_log('HLS GPU encode failed (hw=' . $hwEncoder . '), retrying software | ' . basename($resolvedPath));
                array_map('unlink', glob($hlsDir . '/seg*.ts') ?: []);
                if (file_exists($m3u8)) unlink($m3u8);
                $hwEncoder = 'none';
                $ffmpegCmd = $buildHlsCmd('none');
                $pid = trim(shell_exec('setsid sh -c ' . escapeshellarg('exec ' . $ffmpegCmd) . ' > /dev/null & echo $!'));
            }
        }

        file_put_contents($pidFile, $pid);
        touch($hlsDir . '/.active');
        // ffmpeg est détaché ici : noter son pid dans le verrou pour qu'un seek du
        // même spectateur puisse le remplacer au lieu de se voir refuser son créneau.
        uhdSlotRecordPid($uhdFp, $uhdHolder, (int)$pid);

        // Cleanup background : tient le flock tant que ffmpeg tourne, puis attend 2min d'inactivité
        $activeFile = escapeshellarg($hlsDir . '/.active');
        $startupLockFile = escapeshellarg($hlsDir . '/.startup.lock');
        // Avant rm -rf, vérifier qu'un nouveau ffmpeg n'a pas pris le relais
        // (le stall watchdog peut relancer un transcode avec les mêmes params → même hlsDir)
        // Watchdog : tue ffmpeg après 5 min d'inactivité (client déconnecté), sinon attend mort naturelle
        // Le check+rm est protégé par flock sur .startup.lock pour éviter le TOCTOU
        // (entre la lecture du pidFile et le rm -rf, un nouveau startup pourrait s'intercaler)
        $watchdog = 'while kill -0 ' . (int)$pid . ' 2>/dev/null; do '
            . 'inactive=$(($(date +%s) - $(stat -c %Y ' . $activeFile . ' 2>/dev/null || echo 0))); '
            . 'if [ $inactive -gt 300 ]; then kill -15 ' . (int)$pid . ' 2>/dev/null; sleep 2; kill -9 ' . (int)$pid . ' 2>/dev/null; break; fi; '
            . 'sleep 30; done; ';
        $reclaim = 'while [ $(($(date +%s) - $(stat -c %Y ' . $activeFile . ' 2>/dev/null || echo 0))) -lt 120 ]; do sleep 10; done; '
            // fd 8, pas 200 : PHP exec() passe par /bin/sh = dash, qui refuse les
            // descripteurs à plus d'un chiffre — toute la commande échouait au parse.
            . '(flock -x 8; '
            . 'if [ -f ' . escapeshellarg($pidFile) . ' ] && [ "$(cat ' . escapeshellarg($pidFile) . ')" != "' . (int)$pid . '" ]; then exit 0; fi; '
            . 'rm -rf ' . escapeshellarg($hlsDir)
            . ') 8>' . $startupLockFile;
        // No slot here: ffmpeg inherits the slot's lock and holds it while it lives. Holding it in the cleanup too
        // would keep the slot taken for the whole wait before the cache is removed, after ffmpeg is gone.
        $cleanupCmd = buildHlsCleanupCmd($watchdog, $reclaim, '');
        // Pas de relais shell pour le verrou UHD : ffmpeg hérite le descripteur au
        // lancement et tient le verrou jusqu'à sa mort. L'envelopper en plus dans le
        // cleanup n'ajoutait rien et faisait tomber tout le cleanup (relais du slot,
        // watchdog, rm) dès qu'acquireUHDSlot dégradait en flux mémoire.
        if ($slotFp) fclose($slotFp);
        if ($uhdFp) fclose($uhdFp);
        exec($cleanupCmd);
    } else {
        // Session existante — marquer activité
        touch($hlsDir . '/.active');
    }

    // Libérer le lock de démarrage
    if ($startupLock) { flock($startupLock, LOCK_UN); fclose($startupLock); }

    // Attendre que le 1er segment soit produit + m3u8 mis à jour (max 30s)
    // Poller seg0.ts plutôt que m3u8 : ffmpeg écrit le header m3u8 (>20 bytes) au
    // démarrage avant la 1ère frame encodée, donc filesize($m3u8)>20 peut être
    // vrai sans aucun segment réel. seg0.ts n'apparaît que quand le 1er chunk
    // de 4s a été encodé, c'est le vrai signal de "stream prêt".
    // 30s vs 15s : HEVC 4K + burnSub peut prendre 15-20s en cold-start sur CPU lent.
    $seg0 = $hlsDir . '/seg0.ts';
    for ($w = 0; $w < 300; $w++) {
        clearstatcache(true, $seg0);
        if (file_exists($seg0)) break;
        // Short-circuit si ffmpeg est mort prématurément (pas la peine d'attendre 30s)
        if ($w > 0 && $w % 20 === 0 && is_file($pidFile)) {
            $pid = (int)file_get_contents($pidFile);
            if ($pid > 0 && !file_exists('/proc/' . $pid)) {
                stream_log('HLS ffmpeg died early | pid=' . $pid . ' | ' . basename($resolvedPath));
                break;
            }
        }
        usleep(100000);
    }
    // Petit délai pour laisser ffmpeg mettre à jour le m3u8 après écriture seg0
    if (file_exists($seg0)) {
        for ($w = 0; $w < 20; $w++) {
            clearstatcache(true, $m3u8);
            if (file_exists($m3u8) && strpos(@file_get_contents($m3u8) ?: '', '#EXTINF') !== false) break;
            usleep(50000);
        }
    }
    if (!file_exists($seg0) || !file_exists($m3u8)) {
        stream_log('HLS timeout waiting for first segment | ' . basename($resolvedPath));
        http_response_code(504);
        header('Content-Type: application/vnd.apple.mpegurl');
        // Réponse m3u8 minimale valide (pas de tag custom non-standard)
        echo "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-ENDLIST\n";
        exit;
    }

    // Réécrire le m3u8 : remplacer les noms de fichier locaux par des URLs absolues
    $m3u8Content = file_get_contents($m3u8);
    $baseStreamUrl = '/dl/' . $token . '?' . ($subPath ? 'p=' . rawurlencode($subPath) . '&' : '')
        . 'stream=hls&audio=' . $audioTrack . '&quality=' . $quality
        . ($burnSub >= 0 ? '&burnSub=' . $burnSub : '')
        . ($startSec > 0 ? '&start=' . $startSec : '')
        . ($filterMode !== 'none' ? '&filter=' . rawurlencode($filterMode) : '');
    $m3u8Rewritten = preg_replace('/^(seg\d+\.ts)$/m', $baseStreamUrl . '&seg=$1', $m3u8Content);

    header('Content-Type: application/vnd.apple.mpegurl');
    header('Cache-Control: no-cache');
    echo $m3u8Rewritten;
    exit;
}
