<?php
/**
 * Fonctions pures réutilisables — extraites de download.php et ctrl.php
 */

require_once __DIR__ . '/media_kinds.php';

// ── Tuning constants ────────────────────────────────────────────────────────
// Adjust these to match your hardware. See CLAUDE.md for rationale.

const PROBE_MAX_CONCURRENT    = 5;              // max parallel ffprobe processes
const PROBE_TIMEOUT           = 10;             // ffprobe timeout (seconds)
const PROBE_WAIT              = 2;              // attente max d'un slot de sonde (seconds)
const UHD_KILL_GRACE          = 3;              // attente de la mort du flux repris (seconds)
const SUBTITLE_EXTRACT_TIMEOUT = 120;           // ffmpeg subtitle extraction timeout (seconds)
const SUBTITLE_TRACK_MAX      = 99;             // max subtitle track index (anti-DoS)
const REMUX_PROBE_REV = 2;                     // revision of the remux fields in probe.php's cached JSON (2: reordering repair); older H.264 entries are read again
const REMUX_REORDER_TARGET = 4;                // frames of delay a repaired stream keeps (x264 never needs more than 2, pyramid hardware encoders 3)
const REMUX_LOOKUP_BUDGET = 4.0;               // whole remux start lookup (all its ffprobe), seconds; the player gives up at 4 s too
const STREAM_SLOT_TIMEOUT     = 15;             // max wait for a stream slot (seconds)
const VMTOUCH_SIZE_LIMIT      = 2 * 1024 * 1024 * 1024; // page-cache warm only files < 2 GB
const LOG_ROTATION_SIZE       = 5 * 1024 * 1024;        // rotate stream.log at 5 MB
const LOG_ROTATION_COUNT      = 3;              // keep 3 rotated log files
const AUTH_MAX_ATTEMPTS       = 10;             // password attempts before lockout
const AUTH_LOGIN_MAX_ATTEMPTS = 5;              // login form attempts per client IP before lockout
const AUTH_LOCKOUT_WINDOW     = 900;            // seconds before the attempt counter resets
const AUTH_FAIL_SLEEP         = 1;              // sleep seconds per failed attempt

// FFmpeg hardware acceleration (overridable via config.php)
defined('FFMPEG_HW_ACCEL')         || define('FFMPEG_HW_ACCEL', 'auto');     // 'auto'|'vaapi'|'nvenc'|'v4l2m2m'|'none'
defined('FFMPEG_VAAPI_DEVICE')     || define('FFMPEG_VAAPI_DEVICE', '/dev/dri/renderD128');

// FFmpeg encoding defaults (overridable via config.php)
defined('FFMPEG_CRF')              || define('FFMPEG_CRF', 22);              // x264 quality (lower = better, 18-28 typical)
defined('FFMPEG_PRESET')           || define('FFMPEG_PRESET', 'veryfast');    // x264 preset live streaming sur 8 cores
defined('FFMPEG_PRESET_HLS')       || define('FFMPEG_PRESET_HLS', 'slow');   // x264 preset HLS (async, pré-généré en arrière-plan)
defined('FFMPEG_THREADS')          || define('FFMPEG_THREADS', 4);           // 50% des 8 cores, laisse marge pour rtorrent/flood/jellyfin
// Décodeur et filtres : sans limite, ffmpeg prend un thread par cœur pour chacun et un seul flux
// court en avance sur toute la machine (AV1 1080p → 720p : ~9 cœurs sur 12, surtout le scale lanczos,
// 14/12/2026). Plafonnés : le même flux tient ~3x le temps réel (~1,5 cœur requis en régime).
// Pas appliqué aux sources UHD/HDR : un 4K HDR demande ~4,5 cœurs pour le temps réel, sans marge.
defined('FFMPEG_DECODE_THREADS')   || define('FFMPEG_DECODE_THREADS', 4);
defined('FFMPEG_FILTER_THREADS')   || define('FFMPEG_FILTER_THREADS', 2);
defined('FFMPEG_AUDIO_BITRATE')    || define('FFMPEG_AUDIO_BITRATE', '192k'); // AAC audio bitrate
defined('FFMPEG_AUDIO_CHANNELS')   || define('FFMPEG_AUDIO_CHANNELS', 2);    // stereo downmix
defined('FFMPEG_GOP_SIZE_DEFAULT') || define('FFMPEG_GOP_SIZE_DEFAULT', 50);  // keyframe interval transcode (2s@25fps, seek-friendly)
defined('FFMPEG_TUNE')             || define('FFMPEG_TUNE', '');              // '' = désactivé, 'film' = archivage (coût CPU élevé en live)
defined('FFMPEG_BFRAMES')          || define('FFMPEG_BFRAMES', 0);           // 0 = defaults x264, sinon 2-3 (qualité++ mais encode plus lent)
defined('FFMPEG_REFS')             || define('FFMPEG_REFS', 0);              // 0 = defaults x264, sinon 3-4 (idem)

// Remux audio sync : -af appliqué à la piste audio en mode -c:v copy.
// Defaults : async=1 + min_hard_comp=0.100 = resampling très doux, hard
// correct uniquement quand la dérive dépasse 100ms. L'ancien async=2000
// était trop agressif et créait des micro-glitches audibles sur fichiers
// proprement timbrés (drift naturel < 5ms compensé en stretch/squeeze).
// Override possible : 'aresample=async=2000:first_pts=0' pour anciens fichiers
// avec drift important, ou '' pour désactiver tout resampling.
defined('FFMPEG_REMUX_AUDIO_FILTER') || define('FFMPEG_REMUX_AUDIO_FILTER', 'aresample=async=1:min_hard_comp=0.100:first_pts=0');

// Remux (-c:v copy). STREAM_REMUX_MODE : 'off' (default: the server refuses stream=remux), 'optin' (server accepts,
// the player asks only where localStorage sb_remux=1 or ?remux=1), 'on' (player's default for eligible files).
// Without it, the old boolean STREAM_REMUX_ENABLED still works (true = on).
// STREAM_REMUX_MAX_KBPS : above this source bitrate the player transcodes (remux sends the source bitrate:
// 100 TB/month quota). 0 = no ceiling.
defined('STREAM_REMUX_MAX_KBPS') || define('STREAM_REMUX_MAX_KBPS', 12000);

// FFmpeg HDR tonemapping — CPU-intensif, nécessite plus de threads (overridable via config.php)
defined('FFMPEG_HDR_THREADS')      || define('FFMPEG_HDR_THREADS', 6);       // tonemapping float32 gourmand (75% des 8 cores)
defined('FFMPEG_HDR_CRF')          || define('FFMPEG_HDR_CRF', 22);         // aligné avec SDR (le tonemapping domine le CPU, pas l'encodage)

// Streaming UHD — mesuré sur ce serveur : décoder du HEVC 10-bit 2160p coûte
// ~2,4 cœurs, soit 73% du pipeline (l'encodage x264 720p n'en pèse que 0,3).
// Seuil sur la HAUTEUR à 1440, pas 2160 : les sorties 4K réelles sont en format
// cinéma (3840x1600, 3840x1608, 3840x1920...) et n'atteignent jamais 2160 de haut.
// Un seuil à 2160 ne détecterait quasiment aucun fichier 4K de la bibliothèque.
// À 4 cœurs physiques, deux transcodes UHD simultanés passent tous les deux
// sous le temps réel — d'où le verrou dédié dans acquireUHDSlot().
defined('STREAM_UHD_MIN_HEIGHT')   || define('STREAM_UHD_MIN_HEIGHT', 1440);

// Debian ne compile pcntl que dans le SAPI CLI : sous FPM la constante SIGTERM
// n'existe pas, et les posix_kill() de fin de flux mouraient en Fatal error.
defined('SIGTERM')                 || define('SIGTERM', 15);

/** Slot file of a stream slot (STREAM_SLOT_DIR lets tests and the recette keep clear of the real slots). */
function streamSlotPath(int $i): string {
    return (defined('STREAM_SLOT_DIR') ? STREAM_SLOT_DIR : '/tmp') . "/sharebox_stream_slot_{$i}.lock";
}

/**
 * Open a slot lock file, or false when it cannot be opened (logged once per slot and request).
 * A file of the same name owned by another user in a sticky /tmp (fs.protected_regular) is refused by the
 * kernel even when its mode allows writing: the slot is skipped instead of a fatal flock(false).
 * @return resource|false
 */
function openStreamSlot(int $i) {
    static $logged = [];
    $path = streamSlotPath($i);
    $fp = @fopen($path, 'c');
    if ($fp === false && !isset($logged[$path])) {
        $logged[$path] = true;
        error_log('sharebox: stream slot lock unusable (owner or permissions): ' . $path);
    }
    return $fp;
}

/**
 * Acquire a stream slot using flock — limits concurrent ffmpeg processes.
 * Tries non-blocking first, falls back to blocking wait on slot 1.
 * @return array{resource, bool} [file pointer, true if had to wait]
 */
function acquireStreamSlot(): array {
    $max = defined('STREAM_MAX_CONCURRENT') ? STREAM_MAX_CONCURRENT : 3;
    $usable = 0;
    for ($i = 1; $i <= $max; $i++) {
        $fp = openStreamSlot($i);
        if ($fp === false) continue;
        $usable++;
        if (flock($fp, LOCK_EX | LOCK_NB)) {
            return [$fp, false];
        }
        fclose($fp);
    }
    // No slot file can be opened (e.g. left behind by another user in a sticky /tmp): waiting cannot help.
    if ($usable === 0) {
        http_response_code(503);
        exit;
    }
    // Tous les slots occupés — polling round-robin avec détection déconnexion
    // ignore_user_abort(false) permet à connection_aborted() de fonctionner
    // même sans output envoyé (pas de headers flush à ce stade)
    ignore_user_abort(false);
    $deadline = microtime(true) + STREAM_SLOT_TIMEOUT;
    while (microtime(true) < $deadline) {
        for ($i = 1; $i <= $max; $i++) {
            $fp = openStreamSlot($i);
            if ($fp === false) continue;
            if (flock($fp, LOCK_EX | LOCK_NB)) return [$fp, true];
            fclose($fp);
        }
        if (connection_aborted()) exit;
        usleep(100000); // 100ms entre chaque tour
    }
    http_response_code(503);
    exit;
}

function releaseStreamSlot(mixed &$fp): void {
    if (!is_resource($fp)) return;
    flock($fp, LOCK_UN);
    fclose($fp);
    $fp = null;
}

/**
 * Chemin du verrou UHD, résolu à l'appel : functions.php est chargé par
 * l'autoload composer avant le bootstrap PHPUnit, une constante figée ici
 * ferait taper les tests dans les verrous de production.
 * Vit dans data/ (0770 www-data) et non /tmp : sur cette machine partagée,
 * n'importe lequel des comptes locaux pourrait pré-créer le fichier dans /tmp
 * et rendre le verrou inouvrable donc inopérant.
 */
function uhdLockPath(): string {
    return defined('UHD_LOCK_PATH') ? UHD_LOCK_PATH : __DIR__ . '/data/stream_uhd.lock';
}

/**
 * Identifie le spectateur qui tient le verrou UHD. Le player relance un
 * transcode à chaque seek ou changement de piste : sans cette identité, un
 * spectateur se ferait refuser son propre flux une seconde après l'avoir lancé.
 */
function uhdHolderId(): string {
    $user = $_SESSION['sharebox_user'] ?? '';
    if ($user !== '') return 'u:' . $user;
    // Not the IP: behind a proxy or a NAT every anonymous viewer shares it, and could take over the slot of another.
    $sid = session_id();
    return $sid !== '' ? 's:' . md5($sid) : 'r:' . bin2hex(random_bytes(8));
}

/**
 * Extrait l'identité du titulaire du contenu brut du verrou, qui porte
 * « titulaire|pid|démarrage » depuis que la reprise HLS a besoin du pid.
 */
function uhdSlotHolder(string $raw): string {
    return explode('|', trim($raw), 3)[0];
}

/**
 * Date de démarrage d'un processus (champ 22 de /proc/pid/stat, en tics depuis
 * le boot). Couplée au pid, elle identifie un processus de façon non ambiguë :
 * l'espace de pid de cette machine se recycle en quelques jours, et un pid seul
 * pourrait désigner le rtorrent ou le ffmpeg d'un autre utilisateur.
 * @return string|null null si le processus n'existe pas ou n'est pas lisible
 */
function procStartTime(int $pid): ?string {
    if ($pid <= 0) return null;
    $stat = @file_get_contents('/proc/' . $pid . '/stat');
    if ($stat === false) return null;
    // Le nom de commande (champ 2) peut contenir des espaces et des parenthèses :
    // on repart de la DERNIÈRE parenthèse fermante, comme le fait procps.
    $tail = substr($stat, (int)strrpos($stat, ')') + 2);
    $fields = explode(' ', $tail);
    return $fields[19] ?? null;   // champ 22 du fichier = index 19 après le nom
}

/**
 * Réserve le droit de transcoder de l'UHD — un seul spectateur à la fois, deux
 * transcodes 2160p concurrents passant tous les deux sous le temps réel.
 * Le flock sert de mutex : le noyau le relâche même si PHP meurt brutalement.
 * Le fichier porte l'identité du titulaire, pour que ses propres relances
 * (seek, changement de piste) reprennent le créneau au lieu d'être refusées.
 * Se libère avec releaseStreamSlot().
 * @param string $holder Identité renvoyée par uhdHolderId()
 * @return resource|null Pointeur à garder ouvert, ou null si un AUTRE spectateur transcode de l'UHD
 */
function acquireUHDSlot(string $holder): mixed {
    $path = uhdLockPath();
    $fp = @fopen($path, 'c+');
    // Verrou illisible (droits, /tmp plein) : laisser passer plutôt que de
    // bloquer tout l'UHD sur un problème qui n'a rien à voir avec la charge.
    if (!$fp) {
        stream_log('UHD verrou inaccessible, transcode autorisé | ' . $path);
        return fopen('php://memory', 'w');
    }

    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        $state = explode('|', trim((string)@file_get_contents($path)), 3);
        if ($state[0] !== $holder) {
            fclose($fp);
            return null;
        }
        // Notre propre flux précédent. Sur le chemin HLS, ffmpeg est détaché et
        // survit à la requête : sans le tuer, un simple seek se ferait refuser son
        // propre créneau. Le pid est celui que stream_hls a enregistré ici.
        $prevPid = (int)($state[1] ?? 0);
        $prevStart = $state[2] ?? '';
        // Vérifier la date de démarrage avant de tuer : un pid relu d'un fichier
        // peut avoir été recyclé et désigner le processus d'un autre utilisateur.
        $killed = false;
        // Plancher à 1 exclu : posix_kill(-1, …) n'est PAS un kill de groupe mais une
        // diffusion à tous les processus signalables. Et ne jamais se tuer soi-même.
        if ($prevPid > 1 && $prevPid !== getmypid()
            && $prevStart !== '' && procStartTime($prevPid) === $prevStart) {
            stream_log('UHD reprise | on tue le flux precedent du meme titulaire | pid=' . $prevPid);
            @posix_kill(-$prevPid, SIGTERM);
            @posix_kill($prevPid, SIGTERM);
            $killed = true;
        }
        // Notre propre flux précédent se termine : lui laisser rendre le verrou.
        $got = false;
        $wait = defined('UHD_TAKEOVER_WAIT') ? (float)UHD_TAKEOVER_WAIT : 3.0;
        // Après un kill, on SAIT que le détenteur s'en va : lui laisser le temps de
        // mourir plutôt que de refuser sur une attente calibrée pour l'autre cas.
        $deadline = microtime(true) + ($killed ? max($wait, UHD_KILL_GRACE) : $wait);
        while (microtime(true) < $deadline) {
            usleep(100000);
            if (flock($fp, LOCK_EX | LOCK_NB)) { $got = true; break; }
        }
        // Le flux précédent tient encore après l'attente : refuser. Laisser
        // passer permettrait à un même appelant de lancer autant de décodages
        // 2160p concurrents qu'il ouvre de requêtes — exactement ce que ce
        // verrou empêche. Un vrai reseek libère bien avant la fin de l'attente.
        if (!$got) {
            stream_log('UHD refus | flux precedent encore actif | ' . $holder);
            fclose($fp);
            return null;
        }
    }

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, $holder);
    fflush($fp);
    return $fp;
}

/**
 * Note le pid du ffmpeg détaché qui va tenir le verrou, pour qu'une reprise par le
 * même spectateur puisse l'interrompre au lieu de se refuser elle-même.
 * @param resource $fp Pointeur renvoyé par acquireUHDSlot()
 */
function uhdSlotRecordPid(mixed $fp, string $holder, int $pid): void {
    if (!is_resource($fp) || $pid <= 0) return;
    $start = procStartTime($pid);
    if ($start === null) return;   // déjà mort : rien à noter
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, $holder . '|' . $pid . '|' . $start);
    fflush($fp);
}

/**
 * Chemin d'un slot de sonde. Dans data/ (0770 www-data) et non /tmp : la
 * détection UHD s'appuie dessus, et dans un /tmp partagé n'importe quel compte
 * local pourrait pré-créer les fichiers pour la mettre hors service.
 */
function probeSlotPath(int $i): string {
    return defined('PROBE_SLOT_DIR') ? PROBE_SLOT_DIR . "/sharebox_probe_slot_{$i}.lock"
                                     : __DIR__ . "/data/probe_slot_{$i}.lock";
}

/**
 * Acquire a probe slot (non-blocking, max 5 concurrent ffprobe processes).
 * Returns file pointer or null if all slots busy → caller should return 429.
 * @return resource|null
 */
function acquireProbeSlot(): mixed {
    for ($i = 1; $i <= PROBE_MAX_CONCURRENT; $i++) {
        $fp = @fopen(probeSlotPath($i), 'w');
        if ($fp !== false && flock($fp, LOCK_EX | LOCK_NB)) return $fp;
        if ($fp !== false) fclose($fp);
    }
    return null;
}

/**
 * Slot of a keyframe_thumb frame grab (max 2 at once). Reachable with a bare share token, and each grab seeks into the file.
 * @return resource|null
 */
function acquireThumbSlot(): mixed {
    $dir = defined('PROBE_SLOT_DIR') ? PROBE_SLOT_DIR . '/sharebox_thumb_slot_' : __DIR__ . '/data/thumb_slot_';
    for ($i = 1; $i <= 2; $i++) {
        $fp = @fopen($dir . $i . '.lock', 'w');
        if ($fp !== false && flock($fp, LOCK_EX | LOCK_NB)) return $fp;
        if ($fp !== false) fclose($fp);
    }
    return null;
}

function releaseProbeSlot(mixed $fp): void {
    if (!is_resource($fp)) return;
    flock($fp, LOCK_UN);
    fclose($fp);
}

/**
 * Formate une taille en octets
 */
function format_taille(int $bytes): string {
    if ($bytes < 1024) return $bytes . ' o';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' Ko';
    if ($bytes < 1073741824) return round($bytes / 1048576, 1) . ' Mo';
    return round($bytes / 1073741824, 2) . ' Go';
}

/**
 * Retourne le type MIME de streaming pour une extension donnée
 */
function get_stream_mime(string $ext): ?string {
    return match($ext) {
        'mp4', 'm4v', 'mov' => 'video/mp4',
        'webm' => 'video/webm',
        'mkv' => 'video/x-matroska',
        'avi', 'divx' => 'video/x-msvideo',
        'ts', 'm2ts', 'mts' => 'video/mp2t',
        'mpg', 'mpeg', 'vob' => 'video/mpeg',
        'wmv' => 'video/x-ms-wmv',
        'flv' => 'video/x-flv',
        'ogm' => 'video/ogg',
        '3gp' => 'video/3gpp',
        'mp3' => 'audio/mpeg',
        'aac', 'm4a', 'm4b' => 'audio/mp4',
        'ogg', 'oga', 'opus' => 'audio/ogg',
        'flac' => 'audio/flac',
        'wav' => 'audio/wav',
        default => null,
    };
}

/**
 * Input options for every ffmpeg/ffprobe that opens a user file. ffmpeg picks the demuxer from the content, not the
 * extension: a DASH or HLS manifest named .mp4 would make it open any file its URLs name. The list holds the demuxers
 * of the extensions get_stream_mime() accepts (the mov and matroska ones are named with commas): mpegts (ts, m2ts, mts, and HLS
 * captures saved under a .mp4 name), mpeg (the MPEG-PS of mpg, mpeg, vob), asf (wmv), flv, avi (divx), ogg (ogm).
 */
function ffmpeg_input_guard(): string {
    return ' -format_whitelist mov,mp4,m4a,3gp,3g2,mj2,matroska,webm,avi,mpegts,mpeg,asf,flv,mp3,aac,ogg,flac,wav -protocol_whitelist file';
}

/**
 * Vérifie récursivement si un dossier contient au moins un fichier vidéo.
 * S'arrête dès le premier trouvé (early return).
 */
function dir_has_video(string $path): bool {
    static $videoExts = ['mp4' => 1, 'm4v' => 1, 'mov' => 1, 'webm' => 1, 'mkv' => 1, 'avi' => 1, 'divx' => 1, 'ts' => 1, 'm2ts' => 1, 'mts' => 1, 'mpg' => 1, 'mpeg' => 1, 'vob' => 1, 'wmv' => 1, 'flv' => 1, 'ogm' => 1, '3gp' => 1];
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        $it->setMaxDepth(3);
        foreach ($it as $f) {
            try {
                if ($f->isFile() && isset($videoExts[strtolower($f->getExtension())])) {
                    return true;
                }
            } catch (\UnexpectedValueException $e) { continue; }
        }
    } catch (\UnexpectedValueException $e) {
        return false;
    }
    return false;
}

/**
 * Retourne 'video', 'audio' ou null selon l'extension du fichier
 */
function get_media_type(string $filename): ?string {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $mime = get_stream_mime($ext);
    if (!$mime) return null;
    return str_starts_with($mime, 'video/') ? 'video' : 'audio';
}

/**
 * Extrait un titre et une année depuis un nom de dossier/fichier média.
 * Ex: "Mobile Suit Gundam 0079" → ['title' => 'Mobile Suit Gundam 0079', 'year' => null]
 *     "Batman.Begins.2005.MULTI.2160p" → ['title' => 'Batman Begins', 'year' => 2005]
 */
function extract_title_year(string $name): array {
    // Retirer l'extension si c'est un fichier
    $clean = pathinfo($name, PATHINFO_EXTENSION) ? pathinfo($name, PATHINFO_FILENAME) : $name;
    // Retirer les tags entre crochets (ex: [Torrent911.com], [1080p], [FR])
    $clean = preg_replace('/\[.*?\]/', '', $clean);
    // Remplacer les séparateurs courants par des espaces
    $clean = preg_replace('/[._()[\]{}:]+/', ' ', $clean);
    // Retirer la numérotation en début (ex: "01 - ", "01. ", "95 - ")
    $clean = preg_replace('/^\s*\d{1,3}\s*[-–.]\s*/', '', $clean);
    // Chercher une année (4 chiffres entre 1950 et 2099)
    // Si range d'années proches (ex: "1997-2003" = série), prendre la première (TMDB indexe par début).
    // Sinon prendre la dernière (ex: "2001 A Space Odyssey 1968" → 1968 est l'année de sortie).
    $year = null;
    if (preg_match_all('/\b((?:19|20)\d{2})\b/', $clean, $m)) {
        $first = (int)reset($m[1]);
        $last = (int)end($m[1]);
        $year = (count($m[1]) > 1 && abs($last - $first) <= 10) ? $first : $last;
    }
    // Remove season/saison markers before cutting to tech tags (they pollute TMDB search)
    // Handles: "Saison 3", "Season 2", "34 Saisons", "4 Seasons", "Season 1-4", "S01-S07"
    // Also handles ordinal forms: "2nd Season", "3rd Season", "1st Season"
    $clean = preg_replace('/\b\d*\s*(saisons?|seasons?)\s*\d*(?:\s*[-–]\s*\d+)?\b/i', ' ', $clean);
    $clean = preg_replace('/\b\d+(st|nd|rd|th)\s+seasons?\b/i', ' ', $clean);
    $clean = preg_replace('/\bS\d{1,2}\s*[-–]\s*S\d{1,2}\b/i', ' ', $clean);
    // Remove common non-title words that confuse TMDB
    $clean = preg_replace('/\b(int[eé]grale|collection|custom|restored|remast(?:er)?ed|pack|films?\s+\d+\s+a\s+\d+|oav|mini\s+film)\b/iu', ' ', $clean);
    // Remove site tags like "Torrent911.com"
    $clean = preg_replace('/\b\w+\.(com|org|net|eu|io)\b/i', '', $clean);
    // Remove "HD Remasted" pattern
    $clean = preg_replace('/\bHD\s+Remast\w*/i', '', $clean);
    // Couper au premier tag technique
    $title = preg_replace('/\b(multi|vff|vfq|truefrench|french|english|vostfr|vost|subfrench|dual|bluray|blu-ray|bdrip|brrip|webrip|web-?dl|hdtv|dvdrip|hdrip|x264|x265|h264|h265|hevc|avc|xvid|divx|avi|mpeg|mpg|10bit|remux|2160p|1080p|720p|480p|uhd|4k|hdr|hdr10|dts|truehd|atmos|aac|ac3|flac|ddp?\d|proper\d?|repack|internal|extended|unrated|directors?-?cut|complete|s\d{1,2}e?\d{0,4}|e\d{2,4})\b.*/i', '', $clean);
    // "DC" = Directors Cut — retire seulement en fin de titre (évite de couper "DC Comics" au début)
    $title = preg_replace('/\s+dc\s*$/i', '', $title);
    // Si on a coupé à l'année, la retirer du titre aussi
    if ($year) {
        $title = preg_replace('/\b' . $year . '\b/', '', $title);
    }
    // Clean trailing junk: dashes, numbers, stray words
    $title = preg_replace('/\s*-\s*$/', '', $title);
    $title = preg_replace('/\s{2,}/', ' ', trim($title));
    // Fallback : le nom brut nettoyé
    if ($title === '') $title = trim($clean);
    // Un code saison/épisode nu (S01, E03...) n'est pas un titre exploitable
    if (preg_match('/^[SE]\d{1,2}$/i', $title)) $title = '';
    // Nom de dossier générique sans contexte → pas de titre exploitable
    if (preg_match('/^(movies?|films?|s[eé]ries?|videos?|specials?|extras?|bonus|ova|oav)$/i', $title)) $title = '';
    return ['title' => $title, 'year' => $year];
}

/**
 * Génère un slug lisible depuis un nom de fichier/dossier
 * Ex: "Batman.Begins.2005.MULTI.2160p.mkv" → "batman-begins-2005-x7k2"
 */
function generate_slug(string $name, PDO $db): string {
    // Retirer l'extension
    $slug = pathinfo($name, PATHINFO_FILENAME);

    // Translittérer les accents (é→e, ü→u, etc.)
    $slug = @iconv('UTF-8', 'ASCII//TRANSLIT', $slug);
    if (!$slug) $slug = pathinfo($name, PATHINFO_FILENAME);
    $slug = strtolower($slug);

    // Remplacer séparateurs courants par des tirets
    $slug = preg_replace('/[\s._()[\]{}]+/', '-', $slug);

    // Couper au premier tag technique (tout ce qui suit est du bruit)
    $slug = preg_replace('/-(multi|vff|vfq|truefrench|french|english|vostfr|subfrench|bluray|blu-ray|bdrip|brrip|webrip|web-?dl|hdtv|dvdrip|hdrip|x264|x265|h264|h265|hevc|avc|10bit|remux|2160p|1080p|720p|480p|uhd|4k|hdr|hdr10|dts|truehd|atmos|aac|ac3|flac|ddp?\d|proper|repack|internal|extended|unrated|directors?-?cut|complete|s\d{2}e?\d{0,2}).*/i', '', $slug);

    // Ne garder que lettres, chiffres, tirets
    $slug = preg_replace('/[^a-z0-9-]/', '', $slug);

    // Nettoyer les tirets multiples et aux extrémités
    $slug = preg_replace('/-{2,}/', '-', $slug);
    $slug = trim($slug, '-');

    // 38 + '-' + 12 de suffixe = 51 chars, la limite des routes /dl/
    if (strlen($slug) > 38) {
        $slug = substr($slug, 0, 38);
        $slug = rtrim($slug, '-');
    }

    // Fallback si slug vide
    if ($slug === '') $slug = 'partage';

    // Ajouter suffixe random (12 chars alphanum, le token fait office de secret)
    $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $attempts = 0;
    do {
        if (++$attempts > 100) {
            throw new RuntimeException('Impossible de générer un token unique après 100 tentatives');
        }
        $suffix = '';
        for ($i = 0; $i < 12; $i++) $suffix .= $chars[random_int(0, 35)];
        $candidate = $slug . '-' . $suffix;
        $check = $db->prepare("SELECT COUNT(*) FROM links WHERE token = :t");
        $check->execute([':t' => $candidate]);
    } while ($check->fetchColumn() > 0);

    return $candidate;
}

/**
 * Calcule la taille totale d'un répertoire récursivement
 */
function dir_size(string $path): int {
    $size = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile()) $size += $file->getSize();
    }
    return $size;
}

/**
 * What a ZIP of $dir holds: the files and folders zip -r would store, except that a symlink is followed only while it stays
 * where ?p= could go (is_path_within() on the share). Skips *.meta and names zip's file list cannot carry.
 * The walk stops as soon as more than $maxFiles entries or more than $maxSize bytes are seen: the caller tests the
 * returned values against its limits, and a partial list is only good for that.
 * @return array{list<string>, int} paths relative to dirname($dir), and their total size
 */
function zip_file_list(string $dir, string $shareRoot, int $maxFiles, int $maxSize): array {
    $parent = dirname($dir);
    $files = [];
    $total = 0;
    $seenDirs = [];
    $walk = function (string $current) use (&$walk, &$files, &$total, &$seenDirs, $parent, $shareRoot, $maxFiles, $maxSize): bool {
        $realDir = realpath($current);
        if ($realDir === false || isset($seenDirs[$realDir])) return false; // a symlink loop comes back to a directory already walked
        $seenDirs[$realDir] = true;
        foreach (scandir($current) ?: [] as $name) {
            if ($name === '.' || $name === '..' || str_ends_with($name, '.meta') || strpbrk($name, "\r\n") !== false) continue;
            $path = $current . '/' . $name;
            if (!is_path_within(realpath($path), $shareRoot) || is_sensitive_path(realpath($path))) continue;
            if (is_dir($path)) {
                $realSub = realpath($path);
                if (!isset($seenDirs[$realSub])) $files[] = substr($path, strlen($parent) + 1) . '/'; // keeps an empty folder
                if ($walk($path)) return true;
            } elseif (is_file($path)) {
                $files[] = substr($path, strlen($parent) + 1);
                $total += (int)filesize($path);
            }
            if (count($files) > $maxFiles || $total > $maxSize) return true;
        }
        return false;
    };
    $walk($dir);
    return [$files, $total];
}

/**
 * Vérifie qu'un chemin résolu reste dans le répertoire de base autorisé
 */
/**
 * Normalize a path to the filesystem encoding (NFD on Linux).
 * Prevents NFC/NFD duplicates in DB by always using realpath() when possible.
 */
function normalize_path(string $path): string {
    $real = realpath($path);
    return $real !== false ? $real : $path;
}

/**
 * True when a stored link path still leads where it was created to lead: it resolves to itself, or only its BASE_PATH prefix is a symlink.
 * A link root swapped for a symlink later would otherwise pass is_path_within(), which follows the base too.
 * Targets under NVME_PATH stay valid (symlinks in BASE_PATH to the NVMe tier are legit).
 */
function link_root_is_intact(string $linkPath, string $basePath, ?string $createdBy = null): bool {
    $real = realpath($linkPath);
    if ($real === false) return false;
    if (defined('NVME_PATH')) {
        $nvme = rtrim(NVME_PATH, '/');
        if ($real === $nvme || str_starts_with($real, $nvme . '/')) return true;
    }
    $link = rtrim($linkPath, '/');
    $base = rtrim($basePath, '/');
    $realBase = realpath($basePath);
    if ($realBase === false) return false;
    $realBase = rtrim($realBase, '/');
    // Stored resolved, as ctrl.php create does: the library root is a symlink and the path is under its target.
    if ($real === $link && str_starts_with($link . '/', $realBase . '/')) return true;
    // The owner's folder may itself be a symlink to another disk (ctrl.php stores the resolved path).
    // A creator name is one path segment: '..' or 'a/b' would widen the owner folder past the library.
    if ($createdBy !== null && preg_match('#^(?!\.\.?$)[^/\0]+$#', $createdBy) && $real === $link) {
        $realOwner = realpath($basePath . $createdBy . '/');
        if ($realOwner !== false && str_starts_with($link . '/', rtrim($realOwner, '/') . '/')) return true;
    }
    if (!str_starts_with($link . '/', $base . '/')) return false;
    return $real === $realBase . substr($link, strlen($base));
}

function is_path_within(string|false $resolvedPath, string $basePath): bool {
    if ($resolvedPath === false) return false;
    $base = rtrim($basePath, '/');
    if ($resolvedPath === $base || str_starts_with($resolvedPath, $base . '/')) {
        return true;
    }
    // $basePath peut etre un symlink : verifier aussi contre sa cible reelle
    $realBase = realpath($basePath);
    if ($realBase !== false) {
        $realBase = rtrim($realBase, '/');
        if ($resolvedPath === $realBase || str_starts_with($resolvedPath, $realBase . '/')) {
            return true;
        }
    }
    // Chemin NVMe : les symlinks dans BASE_PATH peuvent pointer vers NVME_PATH
    if (defined('NVME_PATH')) {
        $nvme = rtrim(NVME_PATH, '/');
        if ($resolvedPath === $nvme || str_starts_with($resolvedPath, $nvme . '/')) {
            return true;
        }
    }
    return false;
}

/**
 * find(1) arguments that leave out what is_sensitive_path() refuses by name, so that `head -N` after
 * find keeps room for real results (a watch folder full of .torrent files used to fill the whole page).
 * is_sensitive_path() stays the authority on what is served.
 */
const SENSITIVE_FIND_EXCLUDES = "! -iname '*.torrent' ! -iname '*.torrent.*' ! -iname '*.libtorrent_resume'"
    . " ! -iname '*.rtorrent' ! -iname '*.fastresume' ! -name '.rtorrent.rc'";

/**
 * find(1) clause that prunes dot entries and HIDDEN_DIRS folders: neither their names nor their
 * content show up, and they do not fill `head` before is_sensitive_path() drops them (a hidden app
 * folder can hold a hundred thousand files). `-name` takes a glob, so glob characters in a
 * HIDDEN_DIRS name are escaped to match it literally, like is_sensitive_path() does.
 */
function sensitive_find_prune(): string {
    $names = ["'.*'"];
    foreach (defined('HIDDEN_DIRS') ? HIDDEN_DIRS : [] as $hidden) {
        // A bare ( or ) would break busybox find's expression; is_sensitive_path() still drops such a folder.
        if (is_string($hidden) && $hidden !== '' && $hidden !== '(' && $hidden !== ')') $names[] = escapeshellarg(addcslashes($hidden, '*?[\\'));
    }
    return '\\( -name ' . implode(' -o -name ', $names) . ' \\) -prune -o';
}

/**
 * Paths never served, whatever the link or the account:
 * - torrent metadata wherever it sits: .torrent and its client renames (.torrent.added, .torrent.loaded…),
 *   rtorrent/libtorrent session files, qBittorrent .fastresume. It carries each member's private-tracker
 *   passkey (session folders, watch folders, files dropped next to the data);
 * - dot folders whose name holds "session" (.session, .rtorrent.session…) and any .rtorrent.rc;
 * - HIDDEN_DIRS, at any depth below BASE_PATH (same rule as the listings);
 * - dot entries directly in BASE_PATH and at the top of each first-level folder (.ssh, .config…):
 *   on a seedbox BASE_PATH holds one folder per user and these are the users' dotfiles. Deeper dot
 *   folders (a release named ".hack//SIGN") stay served.
 */
function is_sensitive_path(string|false $resolvedPath): bool {
    if ($resolvedPath === false) return false;
    if (preg_match('#\.torrent(\.[^/]*)?$#i', $resolvedPath)) return true;
    if (preg_match('#\.(libtorrent_resume|rtorrent|fastresume)$#i', $resolvedPath)) return true;
    if (preg_match('#/\.rtorrent\.rc$#', $resolvedPath)) return true;
    if (preg_match('#/\.[^/]*session[^/]*(/|$)#i', $resolvedPath)) return true;
    $base = rtrim((string)(realpath(BASE_PATH) ?: BASE_PATH), '/');
    if (!str_starts_with($resolvedPath, $base . '/')) return false;
    $segments = explode('/', substr($resolvedPath, strlen($base) + 1));
    $hidden = defined('HIDDEN_DIRS') ? HIDDEN_DIRS : [];
    foreach ($segments as $segment) {
        if (in_array($segment, $hidden, true)) return true;
    }
    if ($segments[0] !== '' && $segments[0][0] === '.') return true;
    return isset($segments[1]) && $segments[1] !== '' && $segments[1][0] === '.';
}

// ── Logging ─────────────────────────────────────────────────────────────────

/**
 * Rotation d'un journal : au-delà de LOG_ROTATION_SIZE, .1 -> .2 -> .3 puis le fichier devient .1.
 */
function rotate_log_file(string $logFile): void {
    if (@filesize($logFile) > LOG_ROTATION_SIZE) {
        for ($r = LOG_ROTATION_COUNT; $r > 1; $r--) @rename($logFile . '.' . ($r - 1), $logFile . '.' . $r);
        @rename($logFile, $logFile . '.1');
    }
}

/**
 * Même rotation pour un journal déjà ouvert par une redirection shell (>>) : un renommage
 * enverrait la suite du lancement dans le .1, que l'admin ne suit pas. On copie puis on vide
 * sur place ; en O_APPEND, le shell continue d'écrire au début du fichier vidé.
 * Sans place pour la copie, le journal est vidé quand même : libérer le disque de share.db
 * passe avant l'historique.
 */
function rotate_appended_log_file(string $logFile): void {
    if (@filesize($logFile) > LOG_ROTATION_SIZE) {
        $copy = $logFile . '.copy';
        if (@copy($logFile, $copy)) {
            for ($r = LOG_ROTATION_COUNT; $r > 1; $r--) @rename($logFile . '.' . ($r - 1), $logFile . '.' . $r);
            @rename($copy, $logFile . '.1');
        } else {
            @unlink($copy);
        }
        @file_put_contents($logFile, '');
    }
}

/**
 * Retourne le chemin vers ffmpeg_errors.log et rotate si nécessaire (5 MB max, 3 fichiers).
 * À appeler juste avant chaque invocation ffmpeg pour éviter que stream.log soit pollué.
 */
function ffmpeg_log_path(): string {
    if (!defined('STREAM_LOG') || !STREAM_LOG) return '/dev/null';
    $logFile = dirname(STREAM_LOG) . '/ffmpeg_errors.log';
    rotate_log_file($logFile);
    return $logFile;
}

/**
 * Log avec rotation (5 MB max, 3 fichiers). Channels : stream, poster, app.
 */
function sharebox_log(string $msg, string $channel = 'stream'): void {
    if (!defined('STREAM_LOG') || !STREAM_LOG) return;
    $logFile = $channel === 'stream' ? STREAM_LOG : dirname(STREAM_LOG) . '/' . $channel . '.log';
    rotate_log_file($logFile);
    $caller = php_sapi_name() === 'cli' ? 'CLI' : ($_SERVER['REMOTE_ADDR'] ?? '-');
    $line = '[' . date('Y-m-d H:i:s') . '] [' . $caller . '] ' . $msg . "\n";
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

/**
 * Trouve le binaire PHP CLI portable.
 * PHP_BINARY pointe vers php-fpm en contexte FPM → inutilisable pour exec().
 * Cherche dans l'ordre : 1) constante PHP_CLI_BINARY override, 2) php à côté
 * de PHP_BINARY (cas typique : /usr/local/sbin/php-fpm + /usr/local/bin/php),
 * 3) fallback sur PATH ('php' tout court).
 */
function find_php_cli(): string {
    if (defined('PHP_CLI_BINARY') && PHP_CLI_BINARY) return PHP_CLI_BINARY;
    // PHP_BINARY en contexte FPM pointe vers php-fpm, pas le CLI.
    // Priorité au binaire versionné (ex: php8.2 sur Debian multi-PHP) pour éviter
    // de tomber sur /usr/bin/php qui peut être une version différente sans pdo_sqlite.
    $ver = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    $binDir = dirname(PHP_BINARY);
    foreach ([
        '/usr/local/bin/php',        // Alpine/Docker (version unique)
        '/usr/bin/php' . $ver,       // Debian multi-PHP: php8.2, php8.4…
        $binDir . '/php',            // même répertoire que PHP_BINARY
        '/usr/bin/php',              // fallback générique (peut être une version différente)
    ] as $candidate) {
        if (is_executable($candidate)) return $candidate;
    }
    return 'php';
}

// Aliases pour compatibilité et lisibilité
function stream_log(string $msg): void { sharebox_log($msg, 'stream'); }
function poster_log(string $msg): void { sharebox_log($msg, 'poster'); }
function app_log(string $msg): void { sharebox_log($msg, 'app'); }
function telemetry_log(string $msg): void { sharebox_log($msg, 'telemetry'); }

// ── TMDB helpers ───────────────────────────────────────────────────────────

/**
 * Construit les variantes de recherche pour un titre (du plus précis au plus large).
 * @return string[]
 */
function tmdb_build_queries(string $title): array {
    $queries = [$title];
    $shorter = preg_replace('/\b(hd|remasted|remastered|complete|integrale|intégrale|collection|pack|coffret)\b.*/i', '', $title);
    $shorter = trim($shorter);
    if ($shorter !== '' && $shorter !== $title) $queries[] = $shorter;
    $words = explode(' ', $title);
    if (count($words) > 3) {
        $half = implode(' ', array_slice($words, 0, (int)ceil(count($words) / 2)));
        if ($half !== $title && $half !== $shorter) $queries[] = $half;
    }
    return $queries;
}

/**
 * Fetch a TMDB API URL with retry on 429/5xx and exponential backoff.
 * @return array|null Decoded JSON or null on failure
 */
/**
 * Fetch TMDB API avec retry exponentiel et erreurs catégorisées.
 *
 * Migré de file_get_contents vers cURL pour :
 *  - Différenciation des erreurs (timeout/DNS/4xx/5xx) loggées séparément
 *  - Support HTTP/2 + connection reuse via curl share handle
 *  - Timeout connect séparé du timeout transfer (évite hang sur DNS lent)
 *  - Retry-After respect sur 429
 *
 * Le 2e param $ctx est ignoré (legacy file_get_contents stream context).
 * Conservé pour compat des callers existants — supprimable après migration totale.
 *
 * @param int $maxRetries Nombre de retries après le premier essai (default 2 = 3 tentatives total)
 * @return array|null Decoded JSON ou null si toutes tentatives échouent
 */
function tmdb_fetch(string $url, $ctx = null, int $maxRetries = 2): ?array {
    static $sh = null;  // share handle (DNS + cookies + ssl session reuse)
    if ($sh === null) {
        $sh = curl_share_init();
        curl_share_setopt($sh, CURLSHOPT_SHARE, CURL_LOCK_DATA_DNS);
        curl_share_setopt($sh, CURLSHOPT_SHARE, CURL_LOCK_DATA_SSL_SESSION);
    }

    $safeUrl = preg_replace('/api_key=[^&]+/', 'api_key=***', $url);

    for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'sharebox/1.0',
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_SHARE          => $sh,
            CURLOPT_HEADER         => true,
        ]);
        $raw      = curl_exec($ch);
        $status   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno    = curl_errno($ch);
        $errMsg   = curl_error($ch);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $headers = $raw !== false ? substr($raw, 0, $headerSize) : '';
        $resp    = $raw !== false ? substr($raw, $headerSize)    : false;

        if ($resp !== false && $errno === 0 && $status >= 200 && $status < 400) {
            return json_decode($resp, true);
        }

        // Catégoriser l'erreur (utile pour debug en prod)
        $errCategory = 'unknown';
        if ($errno === CURLE_OPERATION_TIMEDOUT)        $errCategory = 'timeout';
        elseif ($errno === CURLE_COULDNT_RESOLVE_HOST)  $errCategory = 'dns';
        elseif ($errno === CURLE_COULDNT_CONNECT)       $errCategory = 'connect';
        elseif ($errno === CURLE_SSL_CONNECT_ERROR)     $errCategory = 'ssl';
        elseif ($status === 401)                        $errCategory = 'auth';
        elseif ($status === 404)                        $errCategory = 'not_found';
        elseif ($status === 429)                        $errCategory = 'rate_limit';
        elseif ($status >= 500)                         $errCategory = 'server_5xx';
        elseif ($status >= 400)                         $errCategory = 'client_4xx';

        if ($attempt < $maxRetries) {
            // Erreurs non-retryables : abandonner immédiatement
            if (in_array($errCategory, ['auth', 'not_found', 'client_4xx'], true)) {
                if (function_exists('ai_log')) ai_log('TMDB fetch ' . $errCategory . ' (no retry): ' . $safeUrl);
                return null;
            }
            // Rate limit : respecter Retry-After
            if ($errCategory === 'rate_limit') {
                $wait = 2;
                if (preg_match('/^retry-after:\s*(\d+)/im', $headers, $m)) {
                    $wait = min(5, max(1, (int)$m[1]));
                }
                usleep($wait * 1000000);
            } else {
                // Backoff exponentiel : 500ms, 1000ms, 2000ms
                usleep(500000 * (1 << $attempt));
            }
        } else {
            // Dernière tentative échouée — log avec catégorie
            if (function_exists('ai_log')) {
                ai_log('TMDB fetch failed (' . $errCategory . ', errno=' . $errno
                    . ', status=' . $status . ', err="' . substr($errMsg, 0, 80) . '"): ' . $safeUrl);
            }
        }
    }
    return null;
}

/**
 * Wrapper de tmdb_fetch avec cache SQLite (table tmdb_cache).
 * Idempotent : 2 calls identiques en TTL → 1 seul appel HTTP réseau.
 *
 * Utiliser pour les endpoints search/details qui ne changent pas vite côté TMDB.
 * NE PAS utiliser pour les endpoints write ou time-sensitive.
 *
 * @param int $ttlSec Durée de vie du cache en secondes (default 7 jours).
 *                    Mettre à 0 pour bypass le cache (force refresh).
 * @return array|null Decoded JSON ou null si echec et pas en cache.
 */
function tmdb_fetch_cached(string $url, int $ttlSec = 604800, bool &$fromCache = false): ?array {
    $fromCache = false;
    if ($ttlSec <= 0) return tmdb_fetch($url);

    static $cacheStmt = null, $writeStmt = null;
    try {
        $db = get_db();
        if ($cacheStmt === null) {
            $cacheStmt = $db->prepare("SELECT value FROM tmdb_cache WHERE cache_key = :k AND expires_at > :now");
            $writeStmt = $db->prepare("INSERT INTO tmdb_cache (cache_key, value, expires_at) VALUES (:k, :v, :e)
                                       ON CONFLICT(cache_key) DO UPDATE SET value = :v, expires_at = :e");
        }
    } catch (Exception $e) {
        // DB indisponible → fallback sans cache
        return tmdb_fetch($url);
    }

    $key = md5($url);
    $now = time();

    // Lookup
    $cacheStmt->execute([':k' => $key, ':now' => $now]);
    $hit = $cacheStmt->fetchColumn();
    if ($hit !== false) {
        $decoded = json_decode($hit, true);
        if (is_array($decoded)) { $fromCache = true; return $decoded; }
    }

    // Miss → fetch
    $result = tmdb_fetch($url);
    if ($result !== null) {
        try {
            $writeStmt->execute([
                ':k' => $key,
                ':v' => json_encode($result, JSON_UNESCAPED_UNICODE),
                ':e' => $now + $ttlSec,
            ]);
            // Probabilistic GC : 1/100 cache writes purgent les entrées expirées.
            // Évite un cron dédié et garde la table petite (< 10000 lignes typ).
            if (mt_rand(0, 99) === 0) {
                @$db->prepare("DELETE FROM tmdb_cache WHERE expires_at < :now")
                    ->execute([':now' => $now]);
            }
        } catch (PDOException $e) {
            // Cache write failure non-fatale
        }
    }
    return $result;
}

/**
 * Cherche un titre sur TMDB et retourne TOUS les candidats (pour le pick IA).
 * @return array[] Array of {id, title, year, type, overview, poster}
 */
function tmdb_search_candidates(string $title, ?int $year, string $apiKey, $ctx, int $limit = 15, bool $preferTv = false, bool &$responded = false): array {
    $candidates = [];
    $seenIds = [];
    $responded = false; // true dès qu'un appel TMDB renvoie une réponse valide (≠ échec réseau/5xx)
    $encoded = urlencode($title);

    // On interroge TOUJOURS les deux types (movie ET tv) : c'est le SCORING (popularité +
    // cohérence de type + similarité) qui tranche. Se limiter au type "probable" matchait un
    // film homonyme pour toute série dont preferTv n'avait pas été détecté (Breaking Bad → un
    // film "Breaking Bad Wolf", etc.). preferTv ne sert plus qu'à ordonner et bonifier le score.
    // Année en VRAI paramètre TMDB (year / first_air_date_year), filtré côté serveur.
    $endpoints = $preferTv ? ['tv', 'movie'] : ['movie', 'tv'];
    $perCall = max(6, (int)ceil($limit / 2)); // borne par appel → garantit la diversité de type

    foreach ($endpoints as $endpoint) {
        foreach (['fr', 'en-US'] as $lang) {
            $yearParam = $year ? '&' . ($endpoint === 'tv' ? 'first_air_date_year' : 'year') . '=' . $year : '';
            $url = "https://api.themoviedb.org/3/search/{$endpoint}?api_key={$apiKey}&query={$encoded}&language={$lang}&page=1{$yearParam}";
            $fromCache = false;
            $data = tmdb_fetch_cached($url, 604800, $fromCache);
            if ($data !== null) $responded = true; // TMDB a répondu (même 0 résultat) — pas un échec réseau
            if (!$fromCache) usleep(300000);       // rate-limit : uniquement sur appel réseau réel
            if (!$data || empty($data['results'])) continue;
            $taken = 0;
            foreach ($data['results'] as $r) {
                if (empty($r['poster_path'])) continue;
                $locTitle = $r['title'] ?? $r['name'] ?? null;
                // Déjà vu (autre langue) → on agrège juste la variante de titre pour le scoring.
                if (isset($seenIds[$r['id']])) {
                    if ($locTitle) $candidates[$seenIds[$r['id']]]['titles'][] = $locTitle;
                    continue;
                }
                $origTitle = $r['original_title'] ?? $r['original_name'] ?? null;
                $seenIds[$r['id']] = count($candidates);
                $candidates[] = [
                    'id' => $r['id'],
                    'title' => $locTitle ?? '?',
                    'titles' => array_values(array_filter([$locTitle, $origTitle])), // variantes fr/en/original
                    'original_title' => $origTitle,
                    'year' => substr($r['release_date'] ?? $r['first_air_date'] ?? '', 0, 4),
                    'type' => $r['media_type'] ?? ($endpoint === 'tv' ? 'tv' : 'movie'),
                    'overview' => substr($r['overview'] ?? '', 0, 150),
                    'poster' => 'https://image.tmdb.org/t/p/w300' . $r['poster_path'],
                    'rating' => round((float)($r['vote_average'] ?? 0), 1),
                    'vote_count' => (int)($r['vote_count'] ?? 0),
                ];
                if (++$taken >= $perCall) break;
            }
        }
    }

    return $candidates;
}

/**
 * Cherche le meilleur match TMDB pour un titre, en raccourcissant la requête
 * mot par mot (depuis la fin) jusqu'à dépasser le seuil de confiance.
 * Les releases collent souvent un sous-titre/seconde langue après le vrai titre
 * (« 1BR The Apartement » → « 1BR ») : on garde la requête la PLUS LONGUE qui passe
 * le seuil, et on score contre la requête réellement utilisée pour éviter les dérives.
 *
 * $responded (out) indique si TMDB a répondu au moins une fois : permet à l'appelant de
 * distinguer un vrai « rien trouvé » (on peut abandonner) d'un échec réseau/5xx transitoire
 * (à réessayer plus tard, sans brûler de tentative).
 *
 * @return array|null ['candidate' => array, 'score' => int] ou null si < 35 (seuil bas tmdb_score_to_verified)
 */
function tmdb_match(string $title, ?int $year, bool $preferTv, string $apiKey, $ctx = null, bool &$responded = false): ?array {
    $responded = false;
    $words = explode(' ', trim($title));
    $minWords = max(1, count($words) - 4); // borne la récursion à 5 essais max

    // Une passe word-removal pour une année de recherche donnée (filtre TMDB).
    // Le scoring utilise toujours la VRAIE année (bonus), même quand on relâche le filtre.
    $run = function (?int $searchYear) use ($words, $minWords, $year, $preferTv, $apiKey, $ctx, &$responded): array {
        $best = null;
        $bestScore = 0;
        for ($n = count($words); $n >= $minWords; $n--) {
            $query = implode(' ', array_slice($words, 0, $n));
            if (mb_strlen($query) < 2) break;

            $r = false;
            foreach (tmdb_search_candidates($query, $searchYear, $apiKey, $ctx, 15, $preferTv, $r) as $cand) {
                $score = tmdb_score_candidate($query, $year, $cand, $preferTv); // score contre la requête utilisée
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $cand;
                }
            }
            if ($r) $responded = true;
            if ($bestScore >= 55) break; // match fiable (palier "verified 60") → on arrête de tronquer
        }
        return [$best, $bestScore];
    };

    [$best, $bestScore] = $run($year);
    // Filtre année trop strict (0 candidat retenu) : on relâche le filtre côté recherche,
    // le scoring conserve le bonus d'année. Évite qu'une année off-by-one tue le match.
    if ($bestScore < 35 && $year !== null) {
        [$best, $bestScore] = $run(null);
    }

    // 35 = seuil bas de tmdb_score_to_verified (verified=40) : en dessous, aucun match retourné.
    return $bestScore >= 35 ? ['candidate' => $best, 'score' => $bestScore] : null;
}

/**
 * Score a TMDB candidate against an extracted title/year.
 * Returns 0-100 reflecting match confidence.
 *
 * @param array $candidate {id, title, year, type, overview, poster, vote_count?}
 * @param bool $preferTv True if folder context suggests TV (has season subfolders)
 */
function tmdb_score_candidate(string $extractedTitle, ?int $extractedYear, array $candidate, bool $preferTv = false): int {
    $score = 0;

    // ── Title similarity (0-65 points) ──
    $norm = function(string $s): string {
        $s = mb_strtolower($s);
        $trans = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
        $ascii = ($trans !== false) ? trim(preg_replace('/[^a-z0-9 ]/', '', $trans)) : '';
        if ($ascii !== '') {
            $s = $ascii;
        } else {
            // Non-latin (kanji, hangul…): keep as-is, just strip punctuation
            $s = preg_replace('/[\p{P}\p{S}]/u', '', $s);
        }
        return trim(preg_replace('/\s+/', ' ', $s));
    };
    $a = $norm($extractedTitle);
    if ($a === '') return 0;
    // Tronquer pour éviter O(n³) de similar_text sur des noms de release longs
    if (mb_strlen($a) > 80) $a = mb_substr($a, 0, 80);
    $lenA = mb_strlen($a);

    // Score contre TOUTES les variantes de titre (fr + en + original), agrégées par id lors de
    // la recherche bilingue. Crucial pour l'anime/contenu étranger : on cherche en anglais mais
    // TMDB peut renvoyer un titre fr ou japonais ; il suffit qu'UNE variante matche.
    $variants = $candidate['titles'] ?? [];
    foreach ([$candidate['title'] ?? null, $candidate['original_title'] ?? null] as $extra) {
        if ($extra !== null && $extra !== '') $variants[] = $extra;
    }
    $bestPct = 0;
    $bestB = '';
    foreach ($variants as $variant) {
        $b = $norm((string)$variant);
        if ($b === '') continue;
        similar_text($a, $b, $pct);
        // Penalize length divergence to avoid short-title false positives ("One" vs "One Piece")
        $lenB = mb_strlen($b);
        $lenRatio = min($lenA, $lenB) / max($lenA, $lenB);
        if ($lenRatio < 0.5) $pct *= $lenRatio * 1.5;
        if ($pct > $bestPct) { $bestPct = $pct; $bestB = $b; }
    }

    if ($bestB === '') return 0;
    $score += (int)round($bestPct * 0.65);

    // Substring bonus — additive, proportional to length ratio to avoid false positives
    // Skip very short titles (< 4 chars) to prevent "One" matching "One Piece"
    if ($a !== $bestB && mb_strlen($a) >= 4 && (str_contains($bestB, $a) || str_contains($a, $bestB))) {
        $shorter = min(mb_strlen($a), mb_strlen($bestB));
        $longer = max(mb_strlen($a), mb_strlen($bestB));
        $ratio = $shorter / $longer;
        $score += (int)round(8 * $ratio);
    }

    // ── Year (0-15 points) ──
    $cYear = (int)($candidate['year'] ?? 0);
    if ($extractedYear && $cYear) {
        if ($cYear === $extractedYear) {
            $score += 15;
        } elseif (abs($cYear - $extractedYear) <= 1) {
            $score += 10;
        }
    }

    // ── Type coherence (0-18 points) ──
    // preferTv n'est vrai que si le dossier contient des saisons/épisodes : signal FORT de
    // série. On bonifie alors lourdement la TV (et on ne bonifie pas le film) pour battre un
    // film homonyme au titre exact (ex. "Demon Slayer" le film vs la série au sous-titre long).
    // Sans signal de saison (films à plat), on garde la préférence film modérée.
    $cType = $candidate['type'] ?? '';
    if ($preferTv) {
        $score += ($cType === 'tv') ? 18 : 0;
    } elseif ($cType === 'movie') {
        $score += 10;
    } elseif ($cType === 'tv') {
        $score += 3; // pas de signal de saison mais média valide
    }

    // ── Popularity (0-12 points) — finer granularity to break ties ──
    $voteCount = (int)($candidate['vote_count'] ?? 0);
    if ($voteCount > 3000) {
        $score += 12;
    } elseif ($voteCount > 1000) {
        $score += 10;
    } elseif ($voteCount > 500) {
        $score += 8;
    } elseif ($voteCount > 100) {
        $score += 5;
    } elseif ($voteCount > 10) {
        $score += 2;
    }

    return min(100, $score);
}

/**
 * Convert a tmdb_score_candidate score to a verified level.
 */
function tmdb_score_to_verified(int $score): int {
    if ($score >= 80) return 80;
    if ($score >= 55) return 60;
    if ($score >= 35) return 40;
    return 0; // below threshold — no match
}

// ── FFmpeg hardware acceleration ────────────────────────────────────────────

/**
 * Détecte le meilleur encodeur matériel disponible.
 * Priorité : VAAPI → NVENC → V4L2M2M → software.
 * Le résultat est mis en cache dans une variable statique (détection une seule fois par requête).
 *
 * @return string 'vaapi'|'nvenc'|'v4l2m2m'|'none'
 */
function detect_hw_encoder(): string {
    static $cached = null;
    if ($cached !== null) return $cached;

    /** @var string $configured — runtime value, may differ from default via config.php */
    $configured = (string)(defined('FFMPEG_HW_ACCEL') ? FFMPEG_HW_ACCEL : 'auto');

    // Valeur explicite : retourner directement sans détection
    if ($configured !== 'auto') {
        $cached = in_array($configured, ['vaapi', 'nvenc', 'v4l2m2m', 'none'], true)
            ? $configured
            : 'none';
        return $cached;
    }

    // VAAPI (Intel iGPU — le plus courant sur NAS/mini-PC)
    $vaapiDevice = defined('FFMPEG_VAAPI_DEVICE') ? FFMPEG_VAAPI_DEVICE : '/dev/dri/renderD128';
    if (file_exists($vaapiDevice)) {
        $hwaccels = shell_exec('ffmpeg -hwaccels 2>/dev/null') ?? '';
        if (str_contains($hwaccels, 'vaapi')) {
            $cached = 'vaapi';
            return $cached;
        }
    }

    // NVENC (Nvidia GPU) — h264_nvenc peut être compilé dans ffmpeg SANS qu'aucun
    // GPU ne soit présent. Exiger un device NVIDIA réel, sinon on choisirait nvenc
    // sur une machine sans carte → échec runtime "Cannot load libcuda.so.1" et
    // lecture cassée. (VAAPI fait déjà cette vérif de device plus haut.)
    $encoders = shell_exec('ffmpeg -encoders 2>/dev/null') ?? '';
    $hasNvidiaDevice = file_exists('/dev/nvidia0') || file_exists('/dev/nvidiactl');
    if ($hasNvidiaDevice && str_contains($encoders, 'h264_nvenc')) {
        $cached = 'nvenc';
        return $cached;
    }

    // V4L2 M2M (Raspberry Pi 4) — pareil : exiger le device ET l'encodeur, pas l'un
    // ou l'autre (un ffmpeg complet liste h264_v4l2m2m même hors Pi).
    if (file_exists('/dev/video10') && str_contains($encoders, 'h264_v4l2m2m')) {
        $cached = 'v4l2m2m';
        return $cached;
    }

    $cached = 'none';
    return $cached;
}

// ── FFmpeg helpers ──────────────────────────────────────────────────────────

const ALLOWED_QUALITIES = [480, 576, 720, 1080];
const ALLOWED_FILTER_MODES = ['none', 'anime', 'detail', 'night', 'deinterlace', 'hdr'];

function validateQuality(int $quality): int {
    return in_array($quality, ALLOWED_QUALITIES, true) ? $quality : 720;
}

function validateFilterMode(string $mode): string {
    return in_array($mode, ALLOWED_FILTER_MODES, true) ? $mode : 'none';
}

function validateBurnSub(int $burnSub, ?int $subCount = null): int {
    if ($burnSub < 0 || $burnSub >= 50) return -1;
    if ($subCount !== null && $burnSub >= $subCount) return -1;
    return $burnSub;
}

/**
 * Lit les données ffprobe en cache pour un chemin.
 * @return array<string,mixed>|null Le résultat ffprobe décodé, ou null si absent/illisible.
 */
function probe_cache_data(PDO $db, string $path): ?array {
    try {
        $stmt = $db->prepare("SELECT result FROM probe_cache WHERE path = :p");
        $stmt->execute([':p' => $path]);
        if ($row = $stmt->fetch()) {
            $data = json_decode($row['result'], true);
            return is_array($data) ? $data : null;
        }
    } catch (PDOException $e) { /* ignore */ }
    return null;
}

/**
 * Compte les pistes sous-titres d'un fichier via probe_cache.
 */
function getSubtitleCount(PDO $db, string $path): int {
    $data = probe_cache_data($db, $path);
    return $data === null ? 0 : count($data['subtitles'] ?? []);
}

/**
 * Détecte automatiquement si un fichier nécessite le filtre HDR→SDR.
 * @param PDO $db Database connection
 * @param string $path Chemin absolu du fichier
 * @return bool True si le fichier est en HDR (smpte2084, arib-std-b67, smpte428)
 */
function isHDRFile(PDO $db, string $path): bool {
    $data = probe_cache_data($db, $path);
    if ($data === null) {
        return false;
    }
    return in_array($data['colorTransfer'] ?? '', ['smpte2084', 'arib-std-b67', 'smpte428'], true);
}

/**
 * Teste si un AUTRE spectateur tient le verrou UHD, sans le prendre ni l'altérer.
 * @param string $holder Identité renvoyée par uhdHolderId()
 */
function uhdSlotBusy(string $holder): bool {
    $path = uhdLockPath();
    $fp = @fopen($path, 'c+');
    if (!$fp) return false;
    if (flock($fp, LOCK_EX | LOCK_NB)) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return false;
    }
    $busy = uhdSlotHolder((string)@file_get_contents($path)) !== $holder;
    fclose($fp);
    return $busy;
}

/**
 * Hauteur vidéo de la source, sondée à la volée si le cache ffprobe est vide.
 * @param bool $allowProbe false sur les chemins non authentifiés bon marché, pour
 *                         qu'une rafale de requêtes ne déclenche pas autant d'ffprobe
 * @return int|null null si la hauteur reste indéterminable
 */
function sourceVideoHeight(PDO $db, string $path, bool $allowProbe = true): ?int {
    $mtime = @filemtime($path) ?: 0;

    // Lecture sensible au mtime, comme handlers/probe.php : un fichier remplacé au
    // même chemin par une version plus lourde garderait sinon son ancienne hauteur.
    // probe_cache_data() ignore le mtime, on ne s'en sert pas ici.
    foreach ([
        ['SELECT result FROM probe_cache WHERE path = :p AND mtime = :m', 'json'],
        ['SELECT height FROM video_height_cache WHERE path = :p AND mtime = :m', 'int'],
    ] as [$sql, $kind]) {
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute([':p' => $path, ':m' => $mtime]);
            $row = $stmt->fetch(PDO::FETCH_NUM);
            if ($row === false) {
                continue;
            }
            if ($kind === 'int') {
                return (int)$row[0];
            }
            $decoded = json_decode((string)$row[0], true);
            if (is_array($decoded)) {
                return (int)($decoded['videoHeight'] ?? 0);
            }
        } catch (PDOException $e) { /* cache illisible : on sonde */ }
    }

    if (!$allowProbe) {
        return null;
    }

    // Cache vide : la quasi-totalité de la bibliothèque n'a jamais été sondée,
    // et sans hauteur un fichier 2160p passerait pour du SD. ffprobe ne lit que
    // l'en-tête du conteneur ici, mais on reste derrière le sémaphore de sonde
    // pour qu'une rafale de requêtes ne parte pas en fork-bomb ffprobe.
    $slot = null;
    $deadline = microtime(true) + PROBE_WAIT;
    do {
        $slot = acquireProbeSlot();
        if ($slot !== null) {
            break;
        }
        usleep(100000);
    } while (microtime(true) < $deadline);
    if ($slot === null) {
        return null;
    }
    // `timeout` comme partout ailleurs dans le projet : sans borne, un fichier
    // illisible (FIFO, montage lent, conteneur corrompu) bloque le worker PHP
    // et retient un des cinq slots de sonde indéfiniment.
    $out = @shell_exec('timeout ' . PROBE_TIMEOUT . ' ffprobe -v error' . ffmpeg_input_guard() . ' -select_streams v:0'
        . ' -show_entries stream=height -of csv=p=0 ' . escapeshellarg($path) . ' 2>/dev/null');
    releaseProbeSlot($slot);
    $h = (int)trim((string)$out);
    if ($h <= 0) {
        return null;
    }
    // Mémoriser : sans ça chaque requête sur un fichier non indexé relance un
    // ffprobe, et l'endpoint de streaming est atteignable avec un simple lien.
    try {
        $db->prepare('INSERT OR REPLACE INTO video_height_cache (path, mtime, height) VALUES (:p, :m, :h)')
           ->execute([':p' => $path, ':m' => $mtime, ':h' => $h]);
    } catch (PDOException $e) { /* cache en écriture seule optionnel */ }
    return $h;
}

/**
 * Détecte une source au-dessus du 1080p, dont le décodage software domine le
 * coût du transcode.
 * @param PDO $db Database connection
 * @param string $path Chemin absolu (realpath) du fichier
 * @return bool True si la hauteur atteint STREAM_UHD_MIN_HEIGHT, ou si elle reste indéterminable
 */
function isUHDFile(PDO $db, string $path, bool $allowProbe = true): bool {
    $h = sourceVideoHeight($db, $path, $allowProbe);
    // Hauteur indéterminable (cache vide ET sonde indisponible) : compter le
    // fichier comme lourd. Le contraire ferait tomber le verrou en fail-open
    // dès que les slots de sonde sont saturés ou squattés.
    return $h === null ? true : $h >= STREAM_UHD_MIN_HEIGHT;
}

/**
 * Construit le filter_complex ffmpeg pour transcode (avec ou sans burn-in sous-titre).
 *
 * @param string $hwEncoder Encodeur matériel actif ('vaapi'|'nvenc'|'v4l2m2m'|'none').
 *                          Quand 'vaapi', le filtre scale_vaapi remplace scale+lanczos
 *                          et hwupload est injecté pour transférer les frames vers le GPU.
 *                          Les autres modes (hdr, anime, etc.) restent en software même avec GPU.
 */
function buildFilterGraph(int $quality, int $audioTrack, int $burnSub = -1, string $filterMode = 'none', string $hwEncoder = 'none'): string {
    // VAAPI avec filtre mode 'none' : utiliser scale_vaapi + hwupload (tout sur GPU)
    // Les modes avec filtres CPU (hdr, anime, etc.) passent par software — pas de hwupload
    $useVaapiScale = ($hwEncoder === 'vaapi' && $filterMode === 'none');

    if ($useVaapiScale) {
        // scale_vaapi garde le format nv12 natif du GPU ; hwupload transfère vers surface vaapi
        $videoFilters = 'scale_vaapi=w=-2:h=\'min(' . $quality . '\\,ih)\':format=nv12,hwupload';
    } else {
        $scaleFilter = 'scale=-2:\'min(' . $quality . ',ih)\':flags=lanczos';
        // HDR : downscale dans le premier zscale AVANT conversion float32 (2.6x plus rapide)
        // Convertit quality (hauteur) en largeur 16:9 pour réduire les pixels avant le pipeline float32
        $hdrWidth = (int)(ceil($quality * 16 / 9 / 2) * 2); // arrondi pair
        $videoFilters = match($filterMode) {
            'hdr'    => 'zscale=w=\'min(' . $hdrWidth . '\\,iw)\':h=-2:t=linear:npl=100:p=bt709,format=gbrpf32le,tonemap=mobius:desat=0,zscale=t=bt709:m=bt709:r=tv',
            'anime'       => $scaleFilter . ',deband=1thr=0.04:2thr=0.04:3thr=0.04:4thr=0.04,unsharp=5:5:0.7:5:5:0.0',
            'detail'      => $scaleFilter . ',cas=0.5',
            'night'       => $scaleFilter . ',eq=gamma=1.4:brightness=0.05:contrast=1.1',
            'deinterlace' => 'bwdif=mode=send_frame:parity=auto:deint=all,' . $scaleFilter,
            default  => $scaleFilter,
        };
        $videoFilters .= ',format=yuv420p';
    }

    if ($burnSub >= 0) {
        // Scale vidéo d'abord, puis overlay sous-titres (meilleure lisibilité du texte)
        return '"[0:v:0]' . $videoFilters . '[sv];[0:s:' . $burnSub . '][sv]scale2ref[ss][sv2];[sv2][ss]overlay=eof_action=pass[v];'
            . '[0:a:' . $audioTrack . ']aresample=async=3000[a]"';
    }
    return '"[0:v:0]' . $videoFilters . '[v];'
        . '[0:a:' . $audioTrack . ']aresample=async=3000[a]"';
}

/**
 * Vérifie si un fichier a au moins une piste audio (via probe_cache).
 */
function hasAudioTrack(PDO $db, string $path): bool {
    $data = probe_cache_data($db, $path);
    // Pas de données probe → on suppose qu'il y a de l'audio (comportement historique).
    return $data === null ? true : !empty($data['audio']);
}

/**
 * Construit les arguments d'entrée ffmpeg communs.
 *
 * @param string $hwEncoder Encodeur matériel actif. 'vaapi' ajoute les flags
 *                          -hwaccel vaapi -hwaccel_output_format vaapi avant -i,
 *                          requis pour que scale_vaapi reçoive des frames déjà sur GPU.
 *                          Ignoré pour les autres backends (décodage CPU standard).
 */
function buildFfmpegInputArgs(string $filePath, string $seekBefore = '', string $hwEncoder = 'none', string $inputOpts = ''): string {
    $hwFlags = '';
    if ($hwEncoder === 'vaapi') {
        $vaapiDevice = defined('FFMPEG_VAAPI_DEVICE') ? FFMPEG_VAAPI_DEVICE : '/dev/dri/renderD128';
        $hwFlags = ' -hwaccel vaapi -hwaccel_device ' . escapeshellarg($vaapiDevice) . ' -hwaccel_output_format vaapi';
    }
    // Doit dépasser la durée du plus long film : au-delà, ffmpeg termine proprement sur
    // le SIGTERM et le client (qui ne connaît jamais la durée totale d'un flux fragmenté)
    // interprète cette coupure comme un `ended` légitime.
    // ionice -n 0 : un stream actif prend le disque devant les rtorrent (prio 4) ; pas de
    // stream = pas de ffmpeg, les torrents gardent 100%. Le frein global, c'est adaptive-qos.
    return 'timeout 14400 ionice -c 2 -n 0 nice -n 5 ffmpeg -nostdin' . $seekBefore . $hwFlags . $inputOpts . ffmpeg_input_guard() . ' -fflags +genpts+discardcorrupt -i ' . escapeshellarg($filePath);
}

/**
 * Plafonds de threads décodeur + filtres, à passer en $inputOpts de buildFfmpegInputArgs().
 * Vide pour une source lourde (UHD ou tonemapping HDR) : elle a besoin de toute la machine.
 */
function ffmpegThreadCaps(bool $heavySource): string {
    if ($heavySource) return '';
    return ' -threads ' . (int)FFMPEG_DECODE_THREADS
        . ' -filter_threads ' . (int)FFMPEG_FILTER_THREADS
        . ' -filter_complex_threads ' . (int)FFMPEG_FILTER_THREADS;
}

/**
 * Construit les arguments encodeur vidéo+AAC communs.
 *
 * @param string $hwEncoder Encodeur matériel à utiliser ('vaapi'|'nvenc'|'v4l2m2m'|'none').
 *                          'none' (défaut) → libx264 avec les presets configurés.
 *                          Les autres valeurs activent l'encodeur GPU correspondant.
 *                          Note : $isHDR et le filtre 'hdr' forcent software (VAAPI ne
 *                          supporte pas le tonemapping HDR→SDR).
 */
function buildFfmpegCodecArgs(int $gopSize = FFMPEG_GOP_SIZE_DEFAULT, bool $isHDR = false, bool $isHLS = false, string $hwEncoder = 'none'): string {
    // HDR tonemapping nécessite le pipeline CPU (zscale+tonemap) — ignorer le GPU
    $effectiveEncoder = $isHDR ? 'none' : $hwEncoder;

    $audioArgs = ' -c:a aac -ac ' . FFMPEG_AUDIO_CHANNELS . ' -b:a ' . FFMPEG_AUDIO_BITRATE . ' -shortest';
    if ($isHLS) {
        $audioArgs .= ' -force_key_frames "expr:gte(t,n_forced*4)"';
    }

    if ($effectiveEncoder === 'vaapi') {
        // h264_vaapi : QP fixe (pas de CRF), bf=0 (VAAPI ne supporte pas les B-frames en H.264)
        return ' -c:v h264_vaapi -qp 24 -bf 0 -g ' . $gopSize . $audioArgs;
    }

    if ($effectiveEncoder === 'nvenc') {
        // h264_nvenc : preset p4 (bon équilibre vitesse/qualité), cq = équivalent CRF NVENC
        return ' -c:v h264_nvenc -preset p4 -cq 24 -bf 0 -g ' . $gopSize . $audioArgs;
    }

    if ($effectiveEncoder === 'v4l2m2m') {
        // h264_v4l2m2m (Raspberry Pi) : ne supporte pas CRF/CQ, bitrate explicite requis
        return ' -c:v h264_v4l2m2m -b:v 3M -g ' . $gopSize . $audioArgs;
    }

    // Software fallback (libx264)
    $threads = $isHDR ? FFMPEG_HDR_THREADS : FFMPEG_THREADS;
    $crf = $isHDR ? FFMPEG_HDR_CRF : FFMPEG_CRF;
    $preset = $isHLS ? FFMPEG_PRESET_HLS : FFMPEG_PRESET;
    $args = ' -c:v libx264 -preset ' . $preset;
    /** @phpstan-ignore notIdentical.alwaysFalse */
    if (FFMPEG_TUNE !== '') {
        $args .= ' -tune ' . FFMPEG_TUNE;
    }
    $args .= ' -crf ' . $crf
        . ' -profile:v high -level 4.1';
    /** @phpstan-ignore greater.alwaysFalse */
    if (FFMPEG_BFRAMES > 0) {
        $args .= ' -bf ' . FFMPEG_BFRAMES;
    }
    /** @phpstan-ignore greater.alwaysFalse */
    if (FFMPEG_REFS > 0) {
        $args .= ' -refs ' . FFMPEG_REFS;
    }
    $args .= ' -g ' . $gopSize . ' -threads ' . $threads
        . ' -colorspace bt709 -color_primaries bt709 -color_trc bt709'
        . $audioArgs;
    return $args;
}

/**
 * Remux mode: 'off' | 'optin' | 'on'. STREAM_REMUX_MODE wins; otherwise the old boolean
 * STREAM_REMUX_ENABLED (true = 'on'); otherwise 'off'. Any other value counts as 'off'.
 */
function remux_mode(): string {
    if (defined('STREAM_REMUX_MODE')) {
        $m = strtolower(trim((string)constant('STREAM_REMUX_MODE')));
        return in_array($m, ['off', 'optin', 'on'], true) ? $m : 'off';
    }
    return defined('STREAM_REMUX_ENABLED') && constant('STREAM_REMUX_ENABLED') ? 'on' : 'off';
}

/**
 * Margin added to a keyframe time before it goes to `-ss`. ffmpeg backs off 3/23 s from the seek target when the
 * demuxer lacks AVFMT_SEEK_TO_PTS (Matroska...) and the video has B-frames: aiming exactly at the keyframe would land
 * on the previous one. MP4/MOV have the flag: a margin there could jump over a keyframe 125 ms after the wanted one.
 */
function remux_seek_margin(string $formatName, int $hasBFrames): float {
    $mp4Like = str_contains($formatName, 'mp4') || str_contains($formatName, 'mov');
    return (!$mp4Like && $hasBFrames > 0) ? 3 / 23 + 0.006 : 0.002;
}

/**
 * Why the delay of a Matroska H.264 cannot be trusted on this window, or null when it can. Two checks hold for every Matroska
 * file, the third only in repair mode ($repair: has_b_frames read in strict mode above REMUX_REORDER_TARGET, the dts shifted by
 * $shift ticks): the median interval between the sorted pts must match the announced cadence (1080i announced 50 i/s whose
 * packets come at 25 i/s computes a delay 360 ms off), and the depth measured on the window (largest gap between decode rank and
 * display rank) must not exceed the declared D (an SPS that lies); in repair mode also stay under REMUX_REORDER_TARGET and prove,
 * by simulating the dts the demuxer will invent (sorted pts delayed by D packets, plus the shift), that none passes its pts.
 * @param list<array<string,mixed>> $packets in decode order
 * @return string|null reason code: cadence | window | timebase | depth | sim (fps and timebase of a repair are checked by remux_parse_start_info())
 */
function remux_reorder_refusal(array $packets, int $D, int $fn, int $fd, int $tickRate, int $shift, bool $repair = true): ?string {
    $fps = $fd > 0 && $fn > 0 ? $fn / $fd : 0.0;   // the caller has refused an absent or out-of-range cadence of a repair already
    if ($repair && $fps <= 0.0) return 'fps';
    if ($repair && $tickRate <= 0) return 'timebase';
    $pts = [];
    foreach ($packets as $p) {
        if (!isset($p['pts_time']) || !is_numeric($p['pts_time'])) continue;
        $pts[] = $repair ? (int)round((float)$p['pts_time'] * $tickRate) : (int)round((float)$p['pts_time'] * 1000000);   // ticks / microseconds
    }
    $n = count($pts);
    if ($n < 8) return $repair ? 'window' : null;
    $unit = $repair ? $tickRate : 1000000;
    $sorted = $pts;
    sort($sorted);
    if ($fps > 0.0) {
        $gaps = [];
        for ($i = 1; $i < $n; $i++) $gaps[] = $sorted[$i] - $sorted[$i - 1];
        sort($gaps);
        if (abs($gaps[intdiv(count($gaps), 2)] / $unit - 1 / $fps) > 0.001) return 'cadence';
    }
    // A window cut short only lowers the depth, never inflates it.
    $rank = array_flip($sorted);          // ties (equal pts) are not a case: they would be refused by the muxer anyway
    $depth = 0;
    foreach ($pts as $i => $t) $depth = max($depth, $i - ($rank[$t] ?? $i));
    if ($depth > $D || ($repair && $depth >= REMUX_REORDER_TARGET)) return 'depth';
    if (!$repair) return null;
    // Simulation: the dts ffmpeg invents for packet N is sorted[N - D] (+ the shift): it must not pass the pts of N.
    for ($i = $D; $i < $n; $i++) if ($pts[$i] < $sorted[$i - $D] + $shift + 1) return 'sim';
    return null;
}

/**
 * Pure part of remux_start_info(): reads the JSON of the bounded ffprobe and computes the start of a remuxed stream.
 * $t is player time (pts - format start_time). Returns null when no keyframe <= t is in the window, or when the repair
 * of an undeclared reordering cannot be guaranteed (then $refusal says why: the caller transcodes).
 *
 * The ffprobe runs in `-strict:v strict`: when the SPS declares no reordering, the H.264 decoder then takes the bound of the
 * level as has_b_frames (D) instead of guessing from the first frames, and the Matroska demuxer makes true dts. A copy of
 * such a file would otherwise glue frames together (dts guessed = pts, then "fixed" by rewriting the pts). In Matroska with
 * D above REMUX_REORDER_TARGET ("repair" mode) the dts are shifted by $dtsShift ticks (-bsf:v setts) so the stream keeps
 * REMUX_REORDER_TARGET frames of delay instead of D. The delay is a property of the file, not of the window: the same
 * for the previous and the next keyframe, and the same whatever window is probed.
 * @param array<string,mixed> $j
 * @return array{prev:float,next:?float,delay:float,ss:float,offsetPrev:float,offsetNext:?float,startTime:float,reorder:string,dtsShift:int,tb:?string}|null
 */
function remux_parse_start_info(array $j, float $t, ?string &$refusal = null): ?array {
    $refusal = null;
    $start = (float)($j['format']['start_time'] ?? 0);
    $fmt = (string)($j['format']['format_name'] ?? '');
    $st = $j['streams'][0] ?? [];
    $hasB = max(0, (int)($st['has_b_frames'] ?? 0));
    $fps = 0.0;
    $fn = $fd = 0;
    if (preg_match('#^(\d+)/(\d+)$#', (string)($st['avg_frame_rate'] ?? ''), $m) && (int)$m[2] > 0) { $fn = (int)$m[1]; $fd = (int)$m[2]; $fps = $fn / $fd; }
    $tb = isset($st['time_base']) && is_string($st['time_base']) && preg_match('#^(\d+)/(\d+)$#', $st['time_base'], $m) && (int)$m[1] > 0 && (int)$m[2] > 0 ? [(int)$m[1], (int)$m[2]] : null;
    $mkv = str_contains($fmt, 'matroska') || str_contains($fmt, 'webm');
    $repair = $mkv && $hasB > REMUX_REORDER_TARGET;
    $dtsShift = 0;
    $delayFix = null;
    if ($repair) {
        if ($tb === null) { $refusal = 'timebase'; return null; }
        // ticks: the stream's time base is Tn/Td seconds per tick. strictTicks = the dts ffmpeg predicts for the first packet
        // (pts - D/fps in whole microseconds, rounded to the tick); S brings the delay down to REMUX_REORDER_TARGET frames.
        $okFps = $fn > 0 && $fd > 0;
        if (!$okFps || $fps < 10.0 || $fps > 120.0) { $refusal = 'fps'; return null; }
        [$tn, $td] = $tb;
        $us = intdiv($hasB * 1000000 * $fd, $fn);
        $strictTicks = intdiv(2 * $us * $td + $tn * 1000000, 2 * $tn * 1000000);
        $dtsShift = intdiv(($hasB - REMUX_REORDER_TARGET) * $fd * $td, $fn * $tn);
        $delayMs = intdiv(($strictTicks - $dtsShift) * 1000 * $tn + $td - 1, $td);   // rounded up to the millisecond
        $delayFix = $delayMs / 1000;
        $why = remux_reorder_refusal($j['packets'] ?? [], $hasB, $fn, $fd, (int)round($td / $tn), $dtsShift);
        if ($why !== null) { $refusal = $why; return null; }
    }
    elseif ($mkv) {
        // Declared depth (or none needed): the delay stays what it was, but a cadence that does not match the packets or a depth
        // above the declared one make it wrong (1080i announced 50 i/s with 25 i/s packets, SPS that lies): unknown, transcode.
        $why = remux_reorder_refusal($j['packets'] ?? [], $hasB, $fn, $fd, 0, 0, false);
        // D = 0 (Lastman BTFX: 50/1 announced, packets every 40 ms, no B-frame): pts = dts, the cadence changes nothing to the delay.
        if ($why !== null && !($why === 'cadence' && $hasB === 0)) { $refusal = $why; return null; }
    }
    $tabs = $t + $start + 0.001;
    $prev = $next = null; // [pts, dts|null]
    foreach (($j['packets'] ?? []) as $p) {
        if (!str_contains((string)($p['flags'] ?? ''), 'K') || !isset($p['pts_time']) || !is_numeric($p['pts_time'])) continue;
        $pts = (float)$p['pts_time'];
        $dts = isset($p['dts_time']) && is_numeric($p['dts_time']) ? (float)$p['dts_time'] : null;
        if ($pts <= $tabs) {
            if ($prev === null || $pts > $prev[0]) $prev = [$pts, $dts];
        } elseif ($next === null || $pts < $next[0]) {
            $next = [$pts, $dts];
        }
    }
    if ($prev === null) {
        // t is before the first keyframe (file starting a few ms into its timeline): start on that keyframe.
        foreach (($j['packets'] ?? []) as $p) {
            if (!str_contains((string)($p['flags'] ?? ''), 'K') || !isset($p['pts_time']) || !is_numeric($p['pts_time'])) continue;
            $pts = (float)$p['pts_time'];
            if ($pts - $tabs > 0.5 || ($prev !== null && $pts >= $prev[0])) continue;
            $prev = [$pts, isset($p['dts_time']) && is_numeric($p['dts_time']) ? (float)$p['dts_time'] : null];
        }
        if ($prev === null) return null;
        $next = null;
        foreach (($j['packets'] ?? []) as $p) {
            if (!str_contains((string)($p['flags'] ?? ''), 'K') || !isset($p['pts_time']) || !is_numeric($p['pts_time'])) continue;
            $pts = (float)$p['pts_time'];
            if ($pts > $prev[0] && ($next === null || $pts < $next[0])) $next = [$pts, isset($p['dts_time']) && is_numeric($p['dts_time']) ? (float)$p['dts_time'] : null];
        }
    }
    $delayOf = static function (array $k) use ($hasB, $fps, $delayFix): float {
        if ($delayFix !== null) return $delayFix;
        if ($k[1] !== null) return max(0.0, $k[0] - $k[1]);
        return ($hasB > 0 && $fps > 0) ? $hasB / $fps : 0.0;
    };
    $delay = $delayOf($prev);
    $kPrev = $prev[0] - $start;
    $kNext = $next === null ? null : $next[0] - $start;
    return [
        'prev' => round($kPrev, 4),
        'next' => $kNext === null ? null : round($kNext, 4),
        'delay' => round($delay, 4),
        'ss' => round($kPrev + remux_seek_margin($fmt, $hasB), 3),
        'offsetPrev' => round($kPrev - $delay, 4),
        'offsetNext' => $next === null ? null : round($kNext - $delayOf($next), 4),
        'startTime' => $start,
        'reorder' => $repair ? 'fix' : 'none',
        'dtsShift' => $dtsShift,
        'tb' => $tb === null ? null : $tb[0] . '/' . $tb[1],
    ];
}

/**
 * Where a remuxed stream asked at player time $t really begins: previous keyframe, next one, what to give `-ss`,
 * and the content time at stream time 0 (the player's S.offset). One bounded ffprobe; the caller holds a probe slot.
 * null = unknown: the caller must not guess (transcode instead). Idempotent: remux_start_info(prev) returns prev.
 * $wantNext: also look for the next keyframe (one more ffprobe when it is not in the first window).
 * $budget: seconds for the whole lookup (several ffprobe may follow each other under one probe slot); once spent, unknown.
 * @return array{prev:float,next:?float,delay:float,ss:float,offsetPrev:float,offsetNext:?float,startTime:float,reorder:string,dtsShift:int,tb:?string}|null
 */
function remux_start_info(string $path, float $t, bool $wantNext = false, float $budget = REMUX_LOOKUP_BUDGET): ?array {
    return remux_start_lookup($path, $t, $wantNext, $budget)['info'];
}

/**
 * remux_start_info() with the reason of an unknown: `failed` = ffprobe did not answer (error, timeout, budget spent:
 * worth asking again), not failed = ffprobe answered and the file has no usable keyframe there (AVI without pts...:
 * the answer will not change, it can be cached). `refused` = ffprobe answered but the repair of an undeclared reordering
 * cannot be guaranteed (reason code of remux_reorder_refusal()): permanent for the file too, the player transcodes.
 * @return array{info:?array{prev:float,next:?float,delay:float,ss:float,offsetPrev:float,offsetNext:?float,startTime:float,reorder:string,dtsShift:int,tb:?string},failed:bool,refused:?string}
 */
function remux_start_lookup(string $path, float $t, bool $wantNext = false, float $budget = REMUX_LOOKUP_BUDGET): array {
    if ($t < 0) $t = 0.0;
    $deadline = microtime(true) + $budget;
    $failed = ['info' => null, 'failed' => true, 'refused' => null];
    $answered = static fn(?array $info): array => ['info' => $info, 'failed' => false, 'refused' => null];
    $refusedWith = static function (string $why) use ($path): array {
        stream_log('REMUX reorder refused | reason=' . $why . ' | ' . basename($path));
        return ['info' => null, 'failed' => false, 'refused' => $why];
    };
    // ffprobe lists packets from the keyframe at or before the seek target, over 13 s. We aim 1 s early so that a
    // start_time of a few ms cannot push the wanted keyframe out of the window. Each call gets what is left of the budget.
    // -strict:v strict: an SPS that declares no reordering is read at the level's bound, with true dts (see remux_parse_start_info()).
    $run = static function (float $abs, int $win = 13) use ($path, $deadline): ?array {
        $left = $deadline - microtime(true);
        if ($left <= 0.05) return null; // `timeout 0` would mean no timeout at all
        $cmd = 'timeout ' . sprintf('%.1f', $left) . ' ionice -c 2 -n 0 nice -n 5 ffprobe -v error' . ffmpeg_input_guard() . ' -strict:v strict -select_streams v:0 -read_intervals '
            . escapeshellarg(sprintf('%.3f%%+%d', max(0.0, $abs), $win))
            . ' -show_entries ' . escapeshellarg('format=start_time,format_name:stream=has_b_frames,avg_frame_rate,time_base:packet=pts_time,dts_time,flags')
            . ' -of json ' . escapeshellarg($path) . ' 2>/dev/null';
        $out = shell_exec($cmd);
        $j = is_string($out) ? json_decode($out, true) : null;
        return is_array($j) && isset($j['format']) ? $j : null; // `{}` or no format = ffprobe did not really answer
    };
    $refusal = null;
    $parse = static function (array $jj, float $tt) use (&$refusal): ?array {
        return remux_parse_start_info($jj, $tt, $refusal);
    };
    $j = $run($t - 1.0);
    if ($j === null) return $failed;
    $start = (float)($j['format']['start_time'] ?? 0);
    // A start_time of seconds (+5 s, +600 s files): the first call aimed at the wrong place, aim again.
    if (abs($start) >= 1.0) {
        $j = $run($t + $start - 1.0);
        if ($j === null) return $failed;
    }
    // A GOP longer than the window (20 s GOPs exist): the listed packets stop before t, so the last keyframe seen is
    // not the one before t. Widen the window to reach t, bounded; still short = unknown (the caller transcodes).
    $reach = static function (array $jj): float {
        $m = -1.0;
        foreach (($jj['packets'] ?? []) as $p) if (isset($p['pts_time']) && is_numeric($p['pts_time'])) $m = max($m, (float)$p['pts_time']);
        return $m;
    };
    $info = $parse($j, $t);
    if ($info === null && $refusal !== null) return $refusedWith($refusal);
    if ($info !== null && $info['next'] === null && $reach($j) < $t + $start - 0.05) {
        $win = (int)ceil($t - $info['prev']) + 14;
        if ($win > 130) return $answered(null);
        $j = $run($t - 1.0 + ($start >= 1.0 || $start <= -1.0 ? $start : 0.0), $win);
        if ($j === null) return $failed;
        $info = $parse($j, $t);
        if ($info === null && $refusal !== null) return $refusedWith($refusal);
        if ($info !== null && $info['next'] === null && $reach($j) < $t + $start - 0.05) return $answered(null);
    }
    if ($info !== null && $wantNext && $info['next'] === null) {
        // The window started on the previous GOP: aim at the keyframe itself to get a full window after it.
        // The next keyframe can be a whole long GOP away (20 s GOPs exist), as far as the widened window of above.
        $j2 = $run($info['prev'] + $start + 0.01, 45);
        $i2 = $j2 === null ? null : $parse($j2, $info['prev']);
        if ($i2 !== null && $i2['prev'] === $info['prev']) $info = $i2;
    }
    return $answered($info);
}

/**
 * ffmpeg command line of a remuxed stream (video copy, audio AAC). $outOpts: extra output options (tests: "-t 3"). $ssSec: `-ss` value from remux_start_info()['ss'],
 * null to start at the beginning of the file. $startInfo: what remux_start_info() (or the probe cache, from the beginning) said about
 * this start; it carries the undeclared-reordering repair (dts shift) and the head offset of a stream started at 0.
 * @param array<string,mixed>|null $startInfo
 */
function buildRemuxCmd(string $path, int $audioTrack, bool $hasAudio, ?float $ssSec, string $logFile, string $outOpts = '', ?float $audioSs = null, ?array $startInfo = null): string {
    // Picture content time 0 at or before the start of the file: the stream starts at the file's first keyframe, no seek.
    if ($audioSs !== null && $audioSs <= 0) $ssSec = null;
    $seek = $ssSec !== null && $ssSec > 0 ? ' -ss ' . escapeshellarg(sprintf('%.3f', $ssSec)) : '';
    // From the beginning of a file whose picture is delayed by more than 0.1 s (4 frames of a repaired file at 24 i/s: 0.167): the
    // picture's first dts is negative, make_zero would move picture and sound alike and leave a hole of (delay - 21 ms) at the head
    // of the sound, which browsers close by playing the sound early (measured 150 ms). Delaying the input by the delay keeps every
    // timestamp >= 0; the sound is padded with silence by aresample's first_pts=0. Files delayed by 0.1 s or less keep their command as is;
    // healthy files above it (a 4-frame delay at 24 i/s, a few MP4s, some Grey's) get the offset too, and lose the hole at the head of the sound.
    if ($seek === '' && $startInfo !== null && (float)($startInfo['delay'] ?? 0) > 0.1 && (float)($startInfo['offsetPrev'] ?? 0) < 0) {
        $seek = ' -itsoffset ' . escapeshellarg(sprintf('%.3f', -(float)$startInfo['offsetPrev']));
    }
    $dtsShift = ($startInfo['reorder'] ?? 'none') === 'fix' ? (int)($startInfo['dtsShift'] ?? 0) : 0;
    $afFilter = FFMPEG_REMUX_AUDIO_FILTER;
    // config.php may define it empty (no audio filter): phpstan only sees the default value
    $audioFilterArg = $afFilter !== '' ? ' -af ' . escapeshellarg($afFilter) : ''; // @phpstan-ignore notIdentical.alwaysTrue
    // The picture starts on its keyframe, 3/23 s or more before `ss`; the sound opened at the same `ss` would start later
    // than the picture and leave a hole at the head of the audio track, which browsers close by playing the sound early
    // (measured 150 ms). The sound gets its own input, cut where the picture's content time 0 is ($audioSs).
    $audioIn = '';
    $aIn = 0;
    if ($hasAudio && $seek !== '' && $ssSec !== null && $ssSec > 0 && $audioSs !== null && $audioSs > 0) {
        $audioIn = ' -ss ' . escapeshellarg(sprintf('%.3f', $audioSs)) . ffmpeg_input_guard() . ' -fflags +genpts+discardcorrupt -i ' . escapeshellarg($path);
        $aIn = 1;
        // Both inputs count from their own -ss; with the picture's first dts at (audioSs - ss) < 0 the muxer's make_zero
        // would push the sound by the same amount (measured: sound 216 ms late). Shifting the picture input by that
        // amount keeps every timestamp >= 0, so nothing is moved: picture and sound both start at content time audioSs.
        $seek .= ' -itsoffset ' . escapeshellarg(sprintf('%.3f', max(0.0, $ssSec - $audioSs)));
    }
    $audioArgs = $hasAudio
        ? ($audioIn . ' -map 0:v:0 -map ' . $aIn . ':a:' . max(0, $audioTrack) . ' -c:a aac -ac ' . FFMPEG_AUDIO_CHANNELS . ' -b:a ' . FFMPEG_AUDIO_BITRATE . $audioFilterArg)
        : ' -map 0:v:0 -an';
    // -fps_mode passthrough keeps the original video PTS; -map_chapters -1: a remuxed file must not grow a bin_data
    // chapter track (some Matroska files carry chapters).
    // -strict:v strict (picture input only): H.264 whose SPS declares no reordering is read at the level's bound, so the Matroska
    // demuxer makes true dts instead of guessing dts = pts (which glued frames together). No effect on files that declare it.
    // setts: a repaired file would then carry the level's whole delay (15 frames); the shift brings it back to 4. The pts are not touched.
    return buildFfmpegInputArgs($path, $seek, 'none', ' -strict:v strict')
        . $audioArgs . ' -dn -map_chapters -1 -c:v copy' . ($dtsShift > 0 ? ' -bsf:v setts=pts=PTS:dts=DTS+' . $dtsShift : '') . ' -fps_mode passthrough'
        . buildFmp4MuxerArgs()
        . ($outOpts !== '' ? ' ' . $outOpts : '')
        . ' -f mp4 -y pipe:1 -loglevel error 2>>' . escapeshellarg($logFile);
}

/**
 * Whether a cached probe (probe.php) has to be read again: an H.264 entry written before the current revision of the remux
 * fields (it would keep an undeclared-reordering file at delay 0, 167 ms out of sync), or one the start lookup never answered.
 * Mode off asks nothing more of ffprobe. A verdict `none` (no usable keyframe) or `refused` (repair not guaranteed) is final.
 * @param array<string,mixed> $d
 */
function probe_entry_is_stale(array $d, string $remuxMode): bool {
    if ($remuxMode === 'off' || ($d['videoCodec'] ?? '') !== 'h264') return false;
    if ((int)($d['remuxRev'] ?? 0) < REMUX_PROBE_REV) return true;
    return ($d['videoDelay'] ?? null) === null && !in_array($d['startLookup'] ?? '', ['none', 'refused'], true);
}

/**
 * What a remuxed stream asked from the beginning (no `start`) needs to know of its file: the delay and head offset (a repaired
 * file starts with a hole at the head of the sound unless the input is delayed) and the dts shift. Read from the probe cache when
 * it is current, else one start lookup at 0 (the caller holds no slot: this takes one). Verdict: ok (info), none (no usable
 * keyframe or not H.264: the command stays what it was), refused (repair not guaranteed: unknown, the player transcodes),
 * failed (ffprobe did not answer or no slot: the caller answers unknown too, the file may hide its reordering and the plain command would serve it badly).
 * @return array{info:?array<string,mixed>, verdict:string}
 */
function remux_zero_start(PDO $db, string $path): array {
    $mtime = @filemtime($path);
    try {
        $q = $db->prepare('SELECT result FROM probe_cache WHERE path = :p AND mtime = :m');
        $q->execute([':p' => $path, ':m' => $mtime]);
        $row = $q->fetch();
    } catch (PDOException $e) { $row = false; }
    $c = $row ? json_decode((string)$row['result'], true) : null;
    if (is_array($c) && !probe_entry_is_stale($c, 'on')) {
        if (($c['videoCodec'] ?? '') !== 'h264') return ['info' => null, 'verdict' => 'none'];
        if (($c['startLookup'] ?? '') === 'refused') return ['info' => null, 'verdict' => 'refused'];
        if (is_numeric($c['videoDelay'] ?? null)) {
            $delay = (float)$c['videoDelay'];
            return ['info' => ['delay' => $delay, 'offsetPrev' => is_numeric($c['videoOffset0'] ?? null) ? (float)$c['videoOffset0'] : -$delay,
                               'reorder' => (string)($c['reorder'] ?? 'none'), 'dtsShift' => (int)($c['dtsShift'] ?? 0)], 'verdict' => 'ok'];
        }
        return ['info' => null, 'verdict' => 'none'];
    }
    $fp = acquireProbeSlot();
    if (!$fp) return ['info' => null, 'verdict' => 'failed'];
    try { $r = remux_start_lookup($path, 0.0); } finally { releaseProbeSlot($fp); }
    if ($r['refused'] !== null) return ['info' => null, 'verdict' => 'refused'];
    if ($r['failed']) return ['info' => null, 'verdict' => 'failed'];
    return $r['info'] === null ? ['info' => null, 'verdict' => 'none'] : ['info' => $r['info'], 'verdict' => 'ok'];
}

/**
 * Arguments muxer fMP4 (fragmented MP4 pour streaming progressif).
 */
function buildFmp4MuxerArgs(): string {
    return ' -avoid_negative_ts make_zero -start_at_zero'
        . ' -max_muxing_queue_size 4096 -min_frag_duration 2000000'
        . ' -movflags frag_keyframe+empty_moov+default_base_moof';
}

/**
 * Retourne le folder_type ('movies' ou 'series') stocké pour un dossier, 'series' par défaut.
 */
function get_folder_type(PDO $db, string $path): string {
    $stmt = $db->prepare("SELECT folder_type FROM folder_posters WHERE path = :p");
    $stmt->execute([':p' => $path]);
    $row = $stmt->fetch();
    return ($row && $row['folder_type']) ? $row['folder_type'] : 'series';
}

/**
 * Assemble la commande de ménage lancée en fond après le démarrage d'un flux HLS.
 * Le watchdog reste HORS des enveloppes flock : ffmpeg hérite les descripteurs au
 * lancement et tient les verrous jusqu'à sa mort, donc un `flock -x` placé devant
 * n'obtiendrait la main qu'une fois ffmpeg fini — le watchdog ne pourrait jamais
 * tuer le flux abandonné qu'il vise.
 * @param string $watchdog Boucle qui tue ffmpeg après inactivité
 * @param string $reclaim  Attente finale puis suppression du cache de segments
 * @param string $slotPath Verrou de slot à retenir, ou '' si aucun
 */
function buildHlsCleanupCmd(string $watchdog, string $reclaim, string $slotPath): string
{
    $inner = $slotPath !== ''
        ? '(flock -x 9; ' . $reclaim . ') 9>' . escapeshellarg($slotPath)
        : $reclaim;
    return '(' . $watchdog . $inner . ') >/dev/null 2>&1 &';
}

/**
 * Calcule les épisodes précédent/suivant pour la navigation dans le player.
 *
 * @param string $subPath   Sous-chemin relatif du fichier courant (ex: "Season1/ep02.mkv")
 * @param string $basePath  Chemin absolu du dossier partagé
 * @param string $baseUrl   URL de base du lien (ex: "/dl/mon-token")
 * @return array{prev: ?array<string, string>, next: ?array<string, string>}
 */
function computeEpisodeNav(string $subPath, string $basePath, string $baseUrl): array {
    $prevFile = null;
    $nextFile = null;

    $parentSub = dirname($subPath);
    $parentDir = ($parentSub === '.') ? $basePath : $basePath . '/' . $parentSub;
    if (is_dir($parentDir)) {
        $siblings = [];
        foreach (scandir($parentDir) as $item) {
            if ($item[0] === '.') continue;
            if (is_file($parentDir . '/' . $item) && get_media_type($item) === 'video') {
                $siblings[] = $item;
            }
        }
        usort($siblings, 'strnatcasecmp');
        $currentName = basename($subPath);
        $idx = array_search($currentName, $siblings, true);
        if ($idx !== false) {
            if ($idx > 0) {
                $pSub = ($parentSub === '.') ? $siblings[$idx - 1] : $parentSub . '/' . $siblings[$idx - 1];
                $prevFile = ['name' => $siblings[$idx - 1], 'url' => $baseUrl . '?p=' . rawurlencode($pSub) . '&play=1', 'pp' => 'p=' . rawurlencode($pSub) . '&'];
            }
            if ($idx < count($siblings) - 1) {
                $nSub = ($parentSub === '.') ? $siblings[$idx + 1] : $parentSub . '/' . $siblings[$idx + 1];
                $nextFile = ['name' => $siblings[$idx + 1], 'url' => $baseUrl . '?p=' . rawurlencode($nSub) . '&play=1', 'pp' => 'p=' . rawurlencode($nSub) . '&'];
            }
        }
    }

    return ['prev' => $prevFile, 'next' => $nextFile];
}

/**
 * Warm le fichier dans le page cache si < 2 Go.
 */
function warmFileCache(string $filePath): void {
    if (!is_file($filePath)) return;
    if (filesize($filePath) < VMTOUCH_SIZE_LIMIT) {
        // Classe idle : le warming ne lit que quand le disque est libre, jamais contre les seeders.
        shell_exec('ionice -c 3 vmtouch -qt ' . escapeshellarg($filePath) . ' >/dev/null 2>&1 &');
    }
}

/**
 * Change le mot de passe d'un utilisateur.
 * Retourne ['ok' => true] ou ['error' => '...'].
 */
function change_password_for_user(PDO $db, string $username, string $currentPwd, string $newPwd, string $confirmPwd): array {
    if (strlen($newPwd) < 8) {
        return ['error' => 'Nouveau mot de passe : 8 caractères minimum'];
    }
    if ($newPwd !== $confirmPwd) {
        return ['error' => 'La confirmation ne correspond pas'];
    }
    $stmt = $db->prepare("SELECT password_hash FROM users WHERE username = ?");
    $stmt->execute([$username]);
    $user = $stmt->fetch();
    if (!$user || !password_verify($currentPwd, $user['password_hash'])) {
        return ['error' => 'Mot de passe actuel incorrect'];
    }
    $db->prepare("UPDATE users SET password_hash = ? WHERE username = ?")
       ->execute([password_hash($newPwd, PASSWORD_BCRYPT), $username]);
    return ['ok' => true];
}

/**
 * Supprime tous les liens expirés de la base.
 * Retourne le nombre de liens supprimés.
 */
function purge_expired_links(PDO $db): int {
    $stmt = $db->prepare("DELETE FROM links WHERE expires_at IS NOT NULL AND expires_at != '' AND expires_at < datetime('now')");
    $stmt->execute();
    return $stmt->rowCount();
}

/**
 * Enregistre un événement dans activity_logs.
 * Silencieux en cas d'erreur.
 */
function log_activity(string $event_type, ?string $username, ?string $ip, ?string $details): void
{
    try {
        $db = get_db();
        $db->prepare(
            "INSERT INTO activity_logs (event_type, username, ip, details) VALUES (?, ?, ?, ?)"
        )->execute([$event_type, $username, $ip, $details]);
        // Purge vieux logs max 1x/heure (évite un DELETE full-scan à chaque insert)
        $purgeFlag = sys_get_temp_dir() . '/sharebox_purge_actlogs';
        if (!file_exists($purgeFlag) || (time() - filemtime($purgeFlag)) > 3600) {
            $db->exec("DELETE FROM activity_logs WHERE created_at < datetime('now', '-90 days')");
            @touch($purgeFlag);
        }
    } catch (\Throwable $e) {
        // Silencieux — les logs ne doivent pas casser l'app
    }
}

/**
 * Serve a file — nginx (X-Accel-Redirect) or PHP direct with Range support.
 * Auto-detects based on XACCEL_PREFIX: non-empty → nginx, empty → PHP.
 */
function serve_file(string $path, string $contentType, string $disposition): void
{
    header('Content-Type: ' . $contentType);
    header('Content-Disposition: ' . $disposition);

    // nginx: delegate to X-Accel-Redirect (zero-copy, supports resume natively)
    if (defined('XACCEL_PREFIX') && XACCEL_PREFIX !== '') {
        $encodedPath = XACCEL_PREFIX . str_replace('%2F', '/', rawurlencode($path));
        header('X-Accel-Redirect: ' . $encodedPath);
        exit;
    }

    // Apache / PHP direct: serve with Range support
    $size = filesize($path);
    set_time_limit(0);
    while (ob_get_level()) {
        ob_end_clean();
    }

    header('Accept-Ranges: bytes');
    $rangeHeader = $_SERVER['HTTP_RANGE'] ?? '';

    if ($rangeHeader && preg_match('/bytes=(\d*)-(\d*)/', $rangeHeader, $m)) {
        if ($m[1] === '' && $m[2] !== '') {
            // Suffix range: bytes=-N → last N bytes
            $start = max(0, $size - (int)$m[2]);
            $end   = $size - 1;
        } else {
            $start = $m[1] !== '' ? (int)$m[1] : 0;
            $end   = $m[2] !== '' ? (int)$m[2] : $size - 1;
        }
        $end = min($end, $size - 1);

        if ($start > $end || $start >= $size) {
            header('HTTP/1.1 416 Range Not Satisfiable');
            header('Content-Range: bytes */' . $size);
            exit;
        }

        $length = $end - $start + 1;
        header('HTTP/1.1 206 Partial Content');
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        header('Content-Length: ' . $length);
        // PHP runs the whole script for HEAD and only drops the body: stop before reading.
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;

        $fh = fopen($path, 'rb');
        if ($fh === false) { http_response_code(500); exit; }
        fseek($fh, $start);
        $remaining = $length;
        ignore_user_abort(false);
        while ($remaining > 0 && !feof($fh) && !connection_aborted()) {
            $chunk = fread($fh, min(65536, $remaining));
            echo $chunk;
            flush();
            $remaining -= strlen($chunk);
        }
        fclose($fh);
    } else {
        header('Content-Length: ' . $size);
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;
        readfile($path);
    }

    exit;
}

// ── Pre-cache of the text subtitle tracks (one background ffmpeg pass for all of them) ──

const SUBTITLE_PRECACHE_MAX = 2;   // pre-cache passes running at once (each reads a whole file)
defined('SUBTITLE_PRECACHE_WAIT') || define('SUBTITLE_PRECACHE_WAIT', 3); // subtitle.php waits this long (s) for a running pre-cache, then answers 503 (the player asks again)
const SUBTITLE_ONDEMAND_MAX_BYTES = SUBTITLE_EXTRACT_TIMEOUT * 80 * 1024 * 1024; // what the on-demand timeout can read at ~80 MB/s: above, only the pre-cache extracts
const SUBTITLE_PRECACHE_RETRY_WITHIN = 30; // a group pass that fails after longer than this (s) is not retried track by track
const SUBTITLE_PRECACHE_CANCEL_TTL = 60;   // no new pre-cache of a file this long (s) after a click on Télécharger (its probe may still be running)
const SUBTITLE_PRECACHE_FAILED_TTL = 600;  // a failed pre-cache is remembered this long (s): no respawn from subtitle.php meanwhile

/** Timeout (s) of a pre-cache pass: 60 s + the whole file at 40 MB/s, within 120..2400. */
function subtitle_precache_timeout(int $bytes): int {
    return max(120, min(2400, 60 + intdiv(max(0, $bytes), 40 * 1024 * 1024)));
}

function subtitle_ondemand_allowed(int $bytes): bool { return $bytes <= SUBTITLE_ONDEMAND_MAX_BYTES; }

/** Failure marker of the pre-cache of one file (next to its lock file). */
function subtitle_precache_failed(string $lockPath): bool {
    clearstatcache(true, $lockPath . '.failed');
    $m = @filemtime($lockPath . '.failed');
    return $m !== false && time() - $m < SUBTITLE_PRECACHE_FAILED_TTL;
}

/**
 * Was the pre-cache of this file cancelled at $since (Unix time) or later?
 * @phpstan-impure another process writes the marker
 */
function subtitle_precache_cancelled(string $lockPath, int $since): bool {
    clearstatcache(true, $lockPath . '.cancel');
    $m = @filemtime($lockPath . '.cancel');
    return $m !== false && $m >= $since;
}

/**
 * The viewer downloads the file: stops its running pre-cache and keeps the probe still on its way from starting one. Not a
 * failure: subtitles asked later are extracted as usual. The worker leads its own session (setsid) and wrote "pid|start time"
 * in the lock file; only ffmpeg and its `timeout` are signalled, so the worker cleans up after itself. Both names: busybox runs
 * `timeout` in another session, and coreutils has not started ffmpeg yet in the first milliseconds.
 * @return bool a running pass was signalled
 */
function subtitle_precache_cancel(string $lockPath): bool {
    @touch($lockPath . '.cancel');
    if (!subtitle_precache_running($lockPath)) return false;
    [$pid, $start] = explode('|', trim((string)@file_get_contents($lockPath)), 2) + [1 => ''];
    $pid = (int)$pid;
    // The start time tells a recycled pid from the worker
    if ($pid <= 1 || $start === '' || procStartTime($pid) !== $start) return false;
    exec('pkill -TERM -s ' . $pid . ' -x "ffmpeg|timeout"', $o, $rc);
    return $rc === 0;
}

/**
 * A probe (fresh or cached before the codec check) as the player must see it: a non-picture track whose codec ffmpeg cannot
 * turn into WebVTT is 'unknown' and labelled so.
 * @param list<array<string,mixed>> $subs
 * @return list<array<string,mixed>>
 */
function subtitle_probe_reclassify(array $subs): array {
    foreach ($subs as &$s) {
        if (($s['type'] ?? '') === 'image') continue;
        $s['type'] = subtitle_text_codec(isset($s['codec']) ? (string)$s['codec'] : null) ? 'text' : 'unknown';
        if ($s['type'] === 'unknown' && !str_contains((string)($s['label'] ?? ''), 'non pris en charge')) $s['label'] = ($s['label'] ?? '') . ' (non pris en charge)';
    }
    unset($s);
    return $subs;
}


/** Codecs ffmpeg turns into WebVTT. A track of any other codec (picture, unknown) is neither extracted nor pre-cached. */
function subtitle_text_codec(?string $codec): bool {
    return in_array(strtolower((string)$codec), ['subrip', 'srt', 'ass', 'ssa', 'webvtt', 'mov_text', 'text', 'subviewer', 'subviewer1', 'microdvd', 'sami', 'realtext', 'jacosub', 'mpl2', 'pjs', 'stl', 'vplayer', 'aqtitle'], true);
}

/**
 * Indexes of the text tracks worth pre-caching in a probe's subtitle list.
 * @param list<array<string,mixed>> $subs
 * @return list<int>
 */
function subtitle_precache_text_tracks(array $subs): array {
    $out = [];
    foreach ($subs as $s) {
        if (($s['type'] ?? '') === 'text' && isset($s['index']) && subtitle_text_codec(isset($s['codec']) ? (string)$s['codec'] : null)) $out[] = (int)$s['index'];
    }
    return $out;
}

function subtitle_precache_dir(): string { return defined('STREAM_SLOT_DIR') ? STREAM_SLOT_DIR : '/tmp'; }

/** Lock file of the pre-cache of one file (flock held by the worker while it runs). */
function subtitle_precache_lock_path(string $path): string {
    return subtitle_precache_dir() . '/sharebox_subprecache_' . md5($path) . '.lock';
}

function subtitle_precache_slot_path(int $i): string {
    return subtitle_precache_dir() . "/sharebox_subprecache_slot_{$i}.lock";
}

/** Takes one of the SUBTITLE_PRECACHE_MAX slots that bound the passes reading a whole file; null when all are taken. */
function subtitle_precache_acquire_slot(): mixed {
    for ($i = 1; $i <= SUBTITLE_PRECACHE_MAX; $i++) {
        $fp = @fopen(subtitle_precache_slot_path($i), 'c');
        if ($fp && flock($fp, LOCK_EX | LOCK_NB)) return $fp;
        if ($fp) fclose($fp);
    }
    return null;
}

/** Is a slot free right now? The worker takes its own a moment later, so this only spares a spawn that would find none. */
function subtitle_precache_slot_free(): bool {
    $fp = subtitle_precache_acquire_slot();
    if (!$fp) return false;
    flock($fp, LOCK_UN);
    fclose($fp);
    return true;
}

/**
 * Is a pre-cache running (or just spawned) for this lock file? The lock is held by the worker; the spawn touches the file
 * first, so a lock file written less than 2 s ago counts too (the worker takes 60+ ms to start and hold it).
 */
function subtitle_precache_running(string $lockPath): bool {
    $fp = @fopen($lockPath, 'r'); // never create it here: a fresh file would look "just spawned"
    if (!$fp) return false;
    $free = flock($fp, LOCK_EX | LOCK_NB);
    if ($free) flock($fp, LOCK_UN);
    fclose($fp);
    if (!$free) return true;
    clearstatcache(true, $lockPath);
    $m = @filemtime($lockPath);
    return $m !== false && time() - $m < 2;
}

/**
 * ffmpeg command line: the file is opened ONCE and every wanted track goes to its own WebVTT file in $tmpDir (s<N>.vtt).
 * Tracks are bounded (0..SUBTITLE_TRACK_MAX) and deduplicated; '' when there is nothing to do. Best-effort I/O (class 2,
 * priority 7): the idle class starves under any concurrent reader and the pass is cut by the timeout, half done.
 * @param list<int> $tracks
 */
function subtitle_precache_cmd(string $path, array $tracks, string $tmpDir, string $logFile, ?int $timeout = null): string {
    $tracks = array_values(array_unique(array_filter(array_map('intval', $tracks), fn($n) => $n >= 0 && $n <= SUBTITLE_TRACK_MAX)));
    if (!$tracks) return '';
    $timeout ??= subtitle_precache_timeout((int)@filesize($path));
    $cmd = 'timeout ' . $timeout . ' ionice -c 2 -n 7 nice -n 10 ffmpeg -nostdin -y -loglevel error' . ffmpeg_input_guard() . ' -i ' . escapeshellarg($path);
    foreach ($tracks as $n) $cmd .= ' -map 0:s:' . $n . ' -f webvtt ' . escapeshellarg(rtrim($tmpDir, '/') . '/s' . $n . '.vtt');
    return $cmd . ' 2>>' . escapeshellarg($logFile);
}

/**
 * The text tracks (indexes) of $textTracks that subtitle_cache does not hold for this file version.
 * @param list<int> $textTracks
 * @return list<int>
 */
function subtitle_precache_missing(PDO $db, string $path, int $mtime, array $textTracks): array {
    $missing = [];
    try {
        $st = $db->prepare('SELECT 1 FROM subtitle_cache WHERE path = :p AND track = :t AND mtime = :m');
        foreach (array_unique(array_map('intval', $textTracks)) as $t) {
            if ($t < 0 || $t > SUBTITLE_TRACK_MAX) continue;
            $st->execute([':p' => $path, ':t' => $t, ':m' => $mtime]);
            if (!$st->fetch()) $missing[] = $t;
        }
    } catch (PDOException $e) { return []; }
    return $missing;
}

/**
 * The worker. 3 = another pre-cache of this file runs, 5 = no slot (SUBTITLE_PRECACHE_MAX passes already running),
 * 1 = nothing to do, 6 = cancelled (subtitle_precache_cancel()), 4 = ffmpeg failed or timed out (what could not be extracted whole is NOT cached), 0 = done.
 * One ffmpeg pass for all tracks in a private temp dir. A pass that does not end with rc 0 (timeout = 124, crash, an
 * undecodable track failing the whole group) leaves truncated files: nothing of it is stored. After a failure other than a
 * timeout the tracks are retried one by one, so one bad track does not cost the good ones. Only whole, valid WebVTT is stored.
 * @param list<int> $tracks
 */
function subtitle_precache_run(string $path, int $mtime, array $tracks, string $dbPath, string $lockPath, string $logFile, ?int $retryWithin = null): int {
    $r = subtitle_precache_run_inner($path, $mtime, $tracks, $dbPath, $lockPath, $logFile, $retryWithin ?? SUBTITLE_PRECACHE_RETRY_WITHIN);
    if ($r === 4) @touch($lockPath . '.failed'); elseif ($r === 0) @unlink($lockPath . '.failed');
    return $r;
}

/** @param list<int> $tracks */
function subtitle_precache_run_inner(string $path, int $mtime, array $tracks, string $dbPath, string $lockPath, string $logFile, int $retryWithin): int {
    $lock = @fopen($lockPath, 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 3;
    $since = time() - 2; // cancelled between the spawn and here counts too
    ftruncate($lock, 0);
    fwrite($lock, getmypid() . '|' . procStartTime((int)getmypid()));
    fflush($lock);
    $slot = subtitle_precache_acquire_slot();
    $tmp = sys_get_temp_dir() . '/sb_subpre_job_' . bin2hex(random_bytes(6));
    try {
        if (!$slot) return 5;
        if (subtitle_precache_cancelled($lockPath, $since)) return 6;
        if (!@mkdir($tmp, 0700)) return 1;
        $db = new PDO('sqlite:' . $dbPath);
        $db->exec('PRAGMA busy_timeout=5000');
        $ins = $db->prepare('INSERT OR REPLACE INTO subtitle_cache (path, track, mtime, vtt) VALUES (:p, :t, :m, :v)');
        $store = function (int $n) use ($tmp, $ins, $path, $mtime): void {
            $f = $tmp . '/s' . $n . '.vtt';
            $vtt = is_file($f) ? (string)file_get_contents($f) : '';
            if ($vtt !== '' && str_starts_with(trim($vtt), 'WEBVTT')) {
                try { $ins->execute([':p' => $path, ':t' => $n, ':m' => $mtime, ':v' => $vtt]); } catch (PDOException $e) { /* locked: asked on demand */ }
            }
        };
        $cmd = subtitle_precache_cmd($path, $tracks, $tmp, $logFile);
        if ($cmd === '') return 1;
        $t0 = microtime(true);
        exec($cmd, $o, $rc);
        if ($rc === 0) { foreach ($tracks as $n) $store((int)$n); return 0; }
        if (subtitle_precache_cancelled($lockPath, $since)) return 6;
        if (in_array($rc, [124, 137, 143], true)) return 4; // timeout / killed: the files are cut, and a second pass would be too
        if (microtime(true) - $t0 > $retryWithin) return 4; // failed late on a big file: one read per track would cost as much again
        // A track ffmpeg cannot decode failed the group: one pass per track, each stored only if its own rc is 0
        $failed = 0;
        foreach (array_unique(array_map('intval', $tracks)) as $n) {
            @unlink($tmp . '/s' . $n . '.vtt');
            $one = subtitle_precache_cmd($path, [$n], $tmp, $logFile);
            if ($one === '') continue;
            exec($one, $o2, $rc2);
            if ($rc2 === 0) $store($n); else $failed++;
            if (subtitle_precache_cancelled($lockPath, $since)) return 6;
            if (in_array($rc2, [124, 137, 143], true)) return 4; // timed out: the next track would too
        }
        return $failed > 0 ? 4 : 0;
    } finally {
        if (is_dir($tmp)) shell_exec('rm -rf -- ' . escapeshellarg($tmp));
        if ($slot) { flock($slot, LOCK_UN); fclose($slot); }
        @touch($lockPath, time() - 10);   // finished: not "just spawned" for the next 2 s
        flock($lock, LOCK_UN); fclose($lock);
    }
}

/** Detached command line of the worker (find_php_cli(): PHP_BINARY is php-fpm under FPM). */
function subtitle_precache_spawn_cmd(string $path, int $mtime, array $tracks, string $dbPath, string $lockPath, string $logFile): string {
    return 'setsid ' . escapeshellarg(find_php_cli()) . ' ' . escapeshellarg(__DIR__ . '/handlers/subtitle_precache.php') . ' ' . escapeshellarg($path) . ' ' . $mtime . ' '
        . escapeshellarg(implode(',', $tracks)) . ' ' . escapeshellarg($dbPath) . ' ' . escapeshellarg($lockPath) . ' ' . escapeshellarg($logFile) . ' >/dev/null 2>&1 &';
}

/**
 * From the probe (fresh or cached): starts, detached, the pre-cache of every text track not cached yet, unless one is already
 * running (or just spawned) for the file. Never waits for it. The lock file is touched first so that a second probe or a
 * subtitle request in the next instants sees it. $subs = the probe's subtitle list ([{index,type,codec},...]).
 * @param list<array<string,mixed>> $subs
 */
function subtitle_precache_spawn(PDO $db, string $path, int $mtime, array $subs): void {
    $missing = subtitle_precache_missing($db, $path, $mtime, subtitle_precache_text_tracks($subs));
    $lockPath = subtitle_precache_lock_path($path);
    // A pass that failed a moment ago (timeout on a huge file...) would fail again: no new full read at every opening
    if (!$missing || subtitle_precache_running($lockPath) || subtitle_precache_failed($lockPath)
        || subtitle_precache_cancelled($lockPath, time() - SUBTITLE_PRECACHE_CANCEL_TTL) || !subtitle_precache_slot_free()) return;
    @touch($lockPath);
    shell_exec(subtitle_precache_spawn_cmd($path, $mtime, $missing, DB_PATH, $lockPath, ffmpeg_log_path()));
    stream_log('SUBTITLE bg-precache | tracks=' . implode(',', $missing) . ' | ' . basename($path));
}

/** subtitle.php, cache miss: waits (bounded) for a running pre-cache of this file to store the track. true = now in the cache. */
function subtitle_precache_wait(PDO $db, string $path, int $track, int $mtime, int $maxSeconds = -1): bool {
    if ($maxSeconds < 0) $maxSeconds = (int)SUBTITLE_PRECACHE_WAIT;
    $lockPath = subtitle_precache_lock_path($path);
    $end = microtime(true) + $maxSeconds;
    $st = $db->prepare('SELECT 1 FROM subtitle_cache WHERE path = :p AND track = :t AND mtime = :m');
    while (subtitle_precache_running($lockPath) && microtime(true) < $end) {
        usleep(250000);
        $st->execute([':p' => $path, ':t' => $track, ':m' => $mtime]);
        if ($st->fetch()) return true;
    }
    $st->execute([':p' => $path, ':t' => $track, ':m' => $mtime]);
    return (bool)$st->fetch();
}

/**
 * Link back to a host site (BACK_LINK_URL). Shown in the authenticated browser
 * (/dl/home); on share links (/dl/<token>) only with BACK_LINK_ON_SHARES = true,
 * for installs where everyone who gets a link also has an account on the host site.
 */
function back_link_html(string $class = 'header-back'): string
{
    if (!defined('BACK_LINK_URL') || BACK_LINK_URL === '') {
        return '';
    }
    if (!defined('SHAREBOX_BROWSE_ENTRY') && !(defined('BACK_LINK_ON_SHARES') && BACK_LINK_ON_SHARES === true)) {
        return '';
    }
    $label = (defined('BACK_LINK_LABEL') && BACK_LINK_LABEL !== '') ? BACK_LINK_LABEL : 'Home';
    return '<a class="' . htmlspecialchars($class, ENT_QUOTES) . '" href="' . htmlspecialchars(BACK_LINK_URL, ENT_QUOTES) . '">&larr; '
        . htmlspecialchars($label, ENT_QUOTES) . '</a>';
}
