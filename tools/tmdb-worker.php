#!/usr/bin/env php
<?php
/**
 * TMDB poster matching via regex + API.
 *
 * Usage: php tools/tmdb-worker.php
 *
 * Flow:
 *   1. ?posters=1 (web, instant) inserts folders with poster_url=NULL
 *   2. This script finds NULLs, extracts titles with regex, searches TMDB
 *   3. Sets verified=60 (raw match) or verified=70 (auto-verified bulk)
 *   4. Entries below verified=90 are re-checked by /tmdb-scan Claude skill
 *   5. Respects human choices: __none__ = user disabled poster, never overwrite
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';

// tmdb-worker.log est alimenté par la redirection >> du lanceur (cron, web) : il tourne ici, au démarrage,
// avant le verrou, pour qu'un lancement du cron le borne aussi pendant un long scan.
rotate_appended_log_file(dirname(DB_PATH) . '/tmdb-worker.log');

$TMDB_API_KEY = defined('TMDB_API_KEY') ? TMDB_API_KEY : '';
if (!$TMDB_API_KEY) {
    fwrite(STDERR, "Error: TMDB_API_KEY not configured in config.php\n");
    exit(1);
}

$VIDEO_EXTS = ['mp4','mkv','avi','m4v','mov','wmv','flv','webm','ts','m2ts','mpg','mpeg'];

// Two separate connections: reader (shared lock) and writer (exclusive lock).
// SQLite WAL can't promote shared→exclusive on the same connection when a
// statement cursor is still open, causing "database is locked" on every UPDATE.
$dbOpts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$dbRead = new PDO('sqlite:' . DB_PATH, null, null, $dbOpts);
$dbRead->exec('PRAGMA journal_mode=WAL');
$dbRead->exec('PRAGMA busy_timeout = 10000');

$db = new PDO('sqlite:' . DB_PATH, null, null, $dbOpts);
$db->exec('PRAGMA journal_mode=WAL');
$db->exec('PRAGMA busy_timeout = 30000');
// No fsync per commit: it runs under the write lock and takes seconds on a busy disk.
$db->exec('PRAGMA synchronous = NORMAL');

// ── Phase 0: Discover folders recursively and populate folder_posters ──
// Crawls BASE_PATH, respects TMDB_MIN_DEPTH and HIDDEN_DIRS.
// Only inserts folders that don't already exist in the DB.
function discover_folders(PDO $db, string $cronLock): int {
    $basePath = rtrim(BASE_PATH, '/');
    $minDepth = defined('TMDB_MIN_DEPTH') ? (int)TMDB_MIN_DEPTH : 0;
    $hiddenDirs = defined('HIDDEN_DIRS') ? HIDDEN_DIRS : [];
    $inserted = 0;

    $stmt = $db->prepare("INSERT OR IGNORE INTO folder_posters (path) VALUES (:p)");

    // Track real paths to detect symlink cycles (setMaxDepth alone doesn't prevent cycles)
    $seenPaths = [];
    $iter = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($basePath, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
            function (SplFileInfo $current, string $key, RecursiveDirectoryIterator $iterator) use ($hiddenDirs, &$seenPaths) {
                if (!$current->isDir()) return false;
                if (in_array($current->getFilename(), $hiddenDirs, true)) return false;
                if ($current->getFilename()[0] === '.') return false;
                // Cycle detection via realpath
                $real = $current->getRealPath();
                if ($real && isset($seenPaths[$real])) return false;
                if ($real) $seenPaths[$real] = true;
                static $SKIP_DIRS = ['vendor', 'node_modules', 'var', 'cache', '__pycache__'];
                if (in_array($current->getFilename(), $SKIP_DIRS, true)) return false;
                return true;
            }
        ),
        RecursiveIteratorIterator::SELF_FIRST,
        RecursiveIteratorIterator::CATCH_GET_CHILD // one unreadable dir must not abort the whole walk
    );
    $iter->setMaxDepth(15);

    // Walk the disk first, write after: the write lock must never be held across disk I/O.
    $paths = [];
    $walked = 0;
    foreach ($iter as $dir) {
        // A long walk must not look like a stale worker to the 15 min check.
        if (++$walked % 500 === 0) @touch($cronLock);
        $path = $dir->getRealPath() ?: $dir->getPathname();
        $rel = ltrim(str_replace($basePath, '', $path), '/');
        $depth = substr_count($rel, '/') + 1;
        if ($depth < $minDepth) continue;

        // Skip folders that contain only non-streamable files (CBR, EPUB, PDF, etc.).
        // Folders with subdirectories are kept — they might be series with season subfolders.
        $contents = @scandir($path, SCANDIR_SORT_NONE);
        if ($contents === false) continue; // unreadable folder: nothing to match
        $hasVideo = false;
        $hasSubdir = false;
        foreach ($contents as $item) {
            if ($item === '.' || $item === '..') continue;
            if (is_dir($path . '/' . $item)) { $hasSubdir = true; break; }
            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
            if (in_array($ext, ['mp4','mkv','avi','m4v','mov','wmv','flv','webm','ts','m2ts','mpg','mpeg'], true)) {
                $hasVideo = true;
                break;
            }
        }
        // Un sous-dossier ne suffit pas : il faut une vidéo plus bas (sinon code, livres, jeux… : jamais d'affiche).
        if (!$hasVideo && !($hasSubdir && sb_has_video_below($path))) continue;

        $paths[] = $path;
    }

    foreach (array_chunk($paths, 200) as $chunk) {
        $db->beginTransaction();
        foreach ($chunk as $path) {
            try {
                $stmt->execute([':p' => $path]);
                if ($stmt->rowCount() > 0) $inserted++;
            } catch (PDOException $e) {}
        }
        $db->commit();
    }

    return $inserted;
}

// ── Single lock file shared with web handler ──
// Web handler checks this file to know if worker is running.
// Stale lock (>15 min): kill old PID and break lock.
$cronLock = dirname(DB_PATH) . '/sharebox_tmdb_cron.lock';
@touch($cronLock); @chmod($cronLock, 0644);
$cronFp = fopen($cronLock, 'c'); // 'c': create if missing, no truncate
if (!$cronFp) { ai_log('SCAN skip — cannot open lock file'); exit(1); }
if (!flock($cronFp, LOCK_EX | LOCK_NB)) {
    // Lock held — check if stale (>15 min)
    if ((time() - filemtime($cronLock)) > 900) {
        $stalePid = (int)@file_get_contents($cronLock);
        if ($stalePid > 1 && file_exists("/proc/$stalePid")) {
            // Verify PID is actually a tmdb-worker before killing (PID reuse protection)
            $cmdline = @file_get_contents("/proc/$stalePid/cmdline");
            if ($cmdline && str_contains($cmdline, 'tmdb-worker')) {
                ai_log("SCAN stale lock detected (>15min), killing old PID $stalePid");
                posix_kill($stalePid, SIGTERM);
                usleep(200000);
            } else {
                ai_log("SCAN stale lock (>15min) but PID $stalePid is not tmdb-worker — breaking lock only");
            }
        } else {
            ai_log('SCAN stale lock detected (>15min), breaking it');
        }
        // Retry lock after killing stale process
        if (!flock($cronFp, LOCK_EX | LOCK_NB)) {
            ai_log('SCAN skip — still locked after stale cleanup');
            fclose($cronFp);
            exit(0);
        }
    } else {
        ai_log('SCAN skip — already running');
        fclose($cronFp);
        exit(0);
    }
}
// Lock acquired — write PID atomically (truncate + write, no unlink)
ftruncate($cronFp, 0);
rewind($cronFp);
fwrite($cronFp, (string)getmypid());
fflush($cronFp);

// Purge ponctuelle : retire l'affiche des dossiers sans aucune vidéo (choix humains verified=100 jamais touchés).
if (in_array('--purge-sans-video', $argv ?? [], true)) {
    $dry = in_array('--dry-run', $argv, true);
    $n = sb_purge_sans_video($db, $dbRead, null, $dry);
    echo ($dry ? 'simulation : ' : '') . "$n lignes passées à __none__ (dossier sans vidéo)\n";
    exit(0);
}
$sbRunStart = $db->query("SELECT datetime('now')")->fetchColumn();

// Under the lock: concurrent launchers must not each walk the whole disk.
try {
    $discovered = discover_folders($db, $cronLock);
    if ($discovered > 0) {
        ai_log("DISCOVER | $discovered new folders found in " . BASE_PATH);
    }
} catch (Exception $e) {
    // A transaction left open here would hold the write lock for the whole run.
    if ($db->inTransaction()) $db->rollBack();
    ai_log('DISCOVER error: ' . $e->getMessage());
}

// ── Main loop: process until nothing left ──
$prevPendingCount = '';
$ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
$deadline = time() + 1800; // pending rows stay in DB, the next run resumes
do {
    // Touch lock to reset mtime — prevents stale detection during legitimate long runs
    @touch($cronLock);
    if (time() > $deadline) {
        ai_log('SCAN | time budget reached, exiting');
        break;
    }

    $rows = $dbRead->query("SELECT rowid, path, match_attempts FROM folder_posters WHERE poster_url IS NULL AND (match_attempts IS NULL OR match_attempts < 3) LIMIT 200")->fetchAll();
    // Pas de vidéo dessous : pas de recherche TMDB, la ligne est close (__none__) et ne sera plus retentée.
    $rows = array_values(array_filter($rows, function ($r) use ($db) {
        if (sb_has_video_below($r['path'])) return true;
        try { $db->prepare("UPDATE folder_posters SET poster_url = '__none__', match_attempts = 3, updated_at = datetime('now') WHERE rowid = :id AND poster_url IS NULL")->execute([':id' => $r['rowid']]); } catch (PDOException $e) {}
        return false;
    }));
    $pendingCount = count($rows);
    ai_log('SCAN start | pending=' . $pendingCount);

    if ($pendingCount === 0) {
        ai_log('SCAN | nothing pending, exiting');
        break;
    }

    // Safety: if count didn't decrease since last pass, we're stuck — exit
    // With progressive retry (match_attempts 0→1→2), pending count may stay the same
    // between passes, so also track the sum of match_attempts to detect progress.
    $attemptsSum = 0;
    foreach ($rows as $r) $attemptsSum += (int)($r['match_attempts'] ?? 0);
    $attemptsKey = $pendingCount . ':' . $attemptsSum;
    if ($attemptsKey === $prevPendingCount) {
        ai_log('SCAN stuck — pending=' . $pendingCount . ' attempts_sum=' . $attemptsSum . ', exiting to avoid infinite loop');
        break;
    }
    $prevPendingCount = $attemptsKey;

    // Group by parent directory, keep rowid + attempt level for DB writes
    $byDir = [];
    $rowIds = [];
    $rowAttempts = [];
    foreach ($rows as $row) {
        $dir = dirname($row['path']);
        $name = basename($row['path']);
        $byDir[$dir][] = $name;
        $rowIds[$dir . chr(0) . $name] = (int)$row['rowid'];
        $rowAttempts[$dir . chr(0) . $name] = (int)($row['match_attempts'] ?? 0);
    }

    $getRowId = function(string $dir, string $name) use (&$rowIds): ?int {
        $key = $dir . chr(0) . $name;
        if (isset($rowIds[$key])) return $rowIds[$key];
        $norm = @iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $name;
        // iconv peut retourner "?????" pour les kanji — ne pas comparer dans ce cas
        if ($norm !== $name && preg_match('/^\?+$/', $norm)) return null;
        foreach ($rowIds as $k => $id) {
            if (!str_starts_with($k, $dir . chr(0))) continue;
            $dbName = substr($k, strlen($dir) + 1);
            $dbNorm = @iconv('UTF-8', 'ASCII//TRANSLIT', $dbName) ?: $dbName;
            if ($dbNorm !== $dbName && preg_match('/^\?+$/', $dbNorm)) continue;
            if ($dbNorm === $norm) return $id;
        }
        return null;
    };

    // Filter: skip directories without media content
    // No explicit transaction — autocommit avoids WAL lock contention
    foreach ($byDir as $dir => $names) {
        if (!is_dir($dir)) { unset($byDir[$dir]); continue; }
        $items = @scandir($dir);
        if ($items === false) { unset($byDir[$dir]); continue; }
        $hasMedia = false;
        foreach ($items as $item) {
            if ($item[0] === '.') continue;
            if (is_dir($dir . '/' . $item)) { $hasMedia = true; break; }
            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
            if (in_array($ext, $VIDEO_EXTS, true)) { $hasMedia = true; break; }
        }
        if (!$hasMedia) {
            foreach ($names as $n) {
                $rid = $getRowId($dir, $n);
                if ($rid) {
                    try {
                        $db->prepare("UPDATE folder_posters SET match_attempts = 1 WHERE rowid = :id")->execute([':id' => $rid]);
                    } catch (PDOException $e) {
                        ai_log('DB error (no-media skip): ' . $e->getMessage());
                    }
                }
            }
            unset($byDir[$dir]);
        }
    }
    // (autocommit — no explicit commit needed)

    $totalFound = 0;
    $totalProcessed = 0;

    // ── Company/Studio detection for movies-type folders ──
    // If parent folder is type=movies and entry is a subfolder (not a video file),
    // try TMDB company search (e.g., "Disney", "DreamWorks" folders)
    foreach ($byDir as $dir => &$names) {
        // Check if parent is a movies folder
        $stmtType = $dbRead->prepare("SELECT folder_type FROM folder_posters WHERE path = :p");
        $stmtType->execute([':p' => $dir]);
        $typeRow = $stmtType->fetch();
        $stmtType->closeCursor(); // an open cursor pins a stale read snapshot
        $isMoviesFolder = ($typeRow && ($typeRow['folder_type'] ?? 'series') === 'movies');

        if ($isMoviesFolder) {
            foreach ($names as $i => $n) {
                $fullPath = $dir . '/' . $n;
                // Skip if not a directory
                if (!is_dir($fullPath)) continue;

                // Try multi-source search (collections > wikimedia > company)
                ai_log('STUDIO try | ' . $n);
                $studioMatch = find_studio_artwork($n, $TMDB_API_KEY, $ctx);

                if ($studioMatch) {
                    $rowId = $getRowId($dir, $n);
                    if ($rowId) {
                        try {
                            $db->prepare("UPDATE folder_posters SET poster_url = :u, tmdb_id = :i, title = :t, overview = :o, verified = 70, tmdb_type = :mt, updated_at = datetime('now') WHERE rowid = :id")
                               ->execute([
                                   ':id' => $rowId,
                                   ':u' => $studioMatch['poster'],
                                   ':i' => $studioMatch['id'],
                                   ':t' => $studioMatch['title'],
                                   ':o' => $studioMatch['overview'] ?? null,
                                   ':mt' => $studioMatch['type']
                               ]);
                            ai_log('STUDIO found | ' . $n . ' → ' . $studioMatch['title'] . ' (source=' . $studioMatch['type'] . ')');
                            $totalFound++;
                            unset($names[$i]); // Remove from normal processing
                        } catch (PDOException $e) {
                            ai_log('DB error (studio write): ' . $e->getMessage());
                        }
                    }
                }
                usleep(100000); // Rate limit (multiple API calls)
            }
            $names = array_values($names); // Re-index after unset
        }
    }
    unset($names); // Break reference

    // ── Build parent context map: if parent already matched, use its title for child searches ──
    $parentContext = [];
    foreach (array_keys($byDir) as $dir) {
        $stmtP = $dbRead->prepare("SELECT tmdb_id, title, tmdb_type FROM folder_posters WHERE path = :p AND poster_url IS NOT NULL AND poster_url != '__none__'");
        $stmtP->execute([':p' => $dir]);
        $pRow = $stmtP->fetch();
        $stmtP->closeCursor();
        if ($pRow) {
            $parentContext[$dir] = $pRow;
        }
    }

    foreach ($byDir as $dir => $names) {
        if (empty($names)) continue; // Skip if all entries were company matches
        if (time() > $deadline) break;
        ai_log('SCAN | dir=' . basename($dir) . ' entries=' . count($names));

        // Detect if dir has season-like subfolders → prefer TV results
        $preferTv = false;
        $dirItems = @scandir($dir);
        if ($dirItems) {
            foreach ($dirItems as $di) {
                if ($di[0] === '.' || !is_dir($dir . '/' . $di)) continue;
                if (preg_match('/^(s\d{1,2}|saison|season|saga|arc|part)/i', $di)) {
                    $preferTv = true;
                    break;
                }
            }
        }
        // Also prefer TV if parent is matched as TV
        if (isset($parentContext[$dir]) && ($parentContext[$dir]['tmdb_type'] ?? '') === 'tv') {
            $preferTv = true;
        }

        // Group files by extracted title to deduplicate TMDB calls
        $titleToFiles = [];
        $noTitle = [];
        foreach ($names as $n) {
            $meta = extract_title_year($n);
            $attempt = $rowAttempts[$dir . chr(0) . $n] ?? 0;

            if (!$meta['title']) {
                // Try parent context for entries with no extractable title
                if (isset($parentContext[$dir])) {
                    // Use parent title + child name as combined search
                    $childClean = preg_replace('/[._\[\](){}]+/', ' ', $n);
                    $childClean = preg_replace('/\b(multi|vff|bluray|1080p|2160p|x264|x265|hevc)\b.*/i', '', $childClean);
                    $childClean = trim($childClean);
                    if ($childClean !== '' && !preg_match('/^(s\d{1,2}|saison\s*\d+|season\s*\d+|e\d{2,4}|saga\s*\d+|arc\s*\d+|part\s*\d+)$/i', $childClean)) {
                        $combined = $parentContext[$dir]['title'] . ' ' . $childClean;
                        $meta = ['title' => $combined, 'year' => null];
                    }
                }
                if (!$meta['title']) { $noTitle[] = $n; continue; }
            }

            $key = $meta['title'] . '|' . ($meta['year'] ?? '');
            $titleToFiles[$key][] = ['name' => $n, 'title' => $meta['title'], 'year' => $meta['year'], 'attempt' => $attempt];
        }

        $found = 0;
        foreach ($titleToFiles as $key => $files) {
            if (time() > $deadline) break;
            // One pass can outlast the 15 min stale check: a healthy worker must not get killed.
            @touch($cronLock);
            $first = $files[0];
            $attempt = $first['attempt'];
            $searchTitle = $first['title'];
            $searchYear = $first['year'];

            // Per-entry TV preference. Signal le plus fiable = la STRUCTURE du dossier, pas le nom :
            // une série a plusieurs épisodes (≥2 vidéos à plat) OU des sous-dossiers de saison /
            // numérotés (Season 1, Saison 3, 01, 02…) ; un film n'a qu'une vidéo. On garde aussi
            // le marqueur S01-S99 dans le nom comme signal complémentaire.
            $entryPreferTv = $preferTv || (bool)preg_match('/\bS\d{1,2}\b/i', $first['name']);
            if (!$entryPreferTv) {
                $entryPath = $dir . '/' . $first['name'];
                if (is_dir($entryPath)) {
                    $videoCount = 0; $seasonish = 0;
                    foreach (@scandir($entryPath) ?: [] as $sub) {
                        if ($sub[0] === '.') continue;
                        $full = $entryPath . '/' . $sub;
                        if (is_dir($full)) {
                            // sous-dossier saison/arc/partie OU purement numérique (01, 02…)
                            if (preg_match('/^(s\d{1,2}\b|saison|season|saga|arc|part|\d{1,3}$)/i', $sub)) $seasonish++;
                        } elseif (in_array(strtolower(pathinfo($sub, PATHINFO_EXTENSION)), $VIDEO_EXTS, true)) {
                            $videoCount++;
                        }
                    }
                    if ($videoCount >= 2 || $seasonish >= 1) $entryPreferTv = true;
                }
            }

            // ── Recherche du meilleur candidat (boucle word-removal + cache + retry) ──
            // tmdb_match raccourcit la requête mot par mot et score contre la requête utilisée.
            // $responded distingue un vrai "rien trouvé" d'un échec réseau/5xx transitoire.
            $responded = false;
            $result = tmdb_match($searchTitle, $searchYear, $entryPreferTv, $TMDB_API_KEY, null, $responded);
            $bestScore = $result['score'] ?? 0;
            $bestMatch = $result['candidate'] ?? null;

            $verified = tmdb_score_to_verified($bestScore);
            $match = null;
            if ($bestMatch && $verified > 0) {
                $match = [
                    'poster' => $bestMatch['poster'],
                    'id' => $bestMatch['id'],
                    'title' => $bestMatch['title'],
                    'overview' => $bestMatch['overview'] ?? null,
                    'year' => $bestMatch['year'],
                    'type' => $bestMatch['type'],
                    'rating' => $bestMatch['rating'] ?? 0,
                ];
            }

            foreach ($files as $f) {
                $rowId = $getRowId($dir, $f['name']);
                if (!$rowId) continue;
                if ($match) {
                    $found++;
                    try {
                        // Worker-matched entries: set ia_checked=1 to avoid permanent "IA pending" spinner.
                        // The verified score (40/60/80) already tells /tmdb-scan which entries need review.
                        $db->prepare("UPDATE folder_posters SET poster_url = :u, tmdb_id = :i, title = :t, overview = :o, verified = :v, tmdb_year = :y, tmdb_type = :mt, tmdb_rating = :r, ia_checked = 1, updated_at = datetime('now') WHERE rowid = :id")
                           ->execute([':id' => $rowId, ':u' => $match['poster'], ':i' => $match['id'], ':t' => $match['title'], ':o' => $match['overview'], ':v' => $verified, ':y' => $match['year'], ':mt' => $match['type'], ':r' => $match['rating']]);
                    } catch (PDOException $e) {
                        ai_log('DB error (match write): ' . $e->getMessage());
                    }
                } elseif ($responded) {
                    // Vrai "rien trouvé" (TMDB a répondu) → on consomme une tentative.
                    // Échec réseau/5xx transitoire : on NE touche pas match_attempts, le
                    // prochain passage cron réessaiera (évite de griller une entrée sur un 502).
                    $nextAttempt = $attempt + 1;
                    try {
                        $db->prepare("UPDATE folder_posters SET match_attempts = :a WHERE rowid = :id")
                           ->execute([':id' => $rowId, ':a' => $nextAttempt]);
                    } catch (PDOException $e) {
                        ai_log('DB error (attempts inc): ' . $e->getMessage());
                    }
                }
            }

            if ($match) {
                ai_log('MATCH | "' . $first['title'] . '" x' . count($files) . ' -> ' . $match['title'] . ' (id=' . $match['id'] . ' score=' . $bestScore . ' verified=' . $verified . ')');
            } elseif (!$responded) {
                ai_log('SKIP  | "' . $first['title'] . '" TMDB injoignable (transitoire) — match_attempts inchangé');
            } else {
                ai_log('WEAK  | "' . $first['title'] . '" best_score=' . $bestScore . ' (below threshold, attempt=' . ($attempt+1) . ')');
            }
        }

        // Increment attempts for entries with no extractable title
        // Exception: bare season/episode codes (S01, Saison 3, etc.) — leave for propagation
        if ($noTitle) {
            foreach ($noTitle as $n) {
                if (preg_match('/^(s\d{1,2}|saison\s*\d+|season\s*\d+|e\d{2,4}|saga\s*\d+|arc\s*\d+|part\s*\d+|partie\s*\d+)$/i', trim($n))) {
                    continue; // propagation will handle
                }
                $rid = $getRowId($dir, $n);
                if ($rid) {
                    $curAttempt = $rowAttempts[$dir . chr(0) . $n] ?? 0;
                    try {
                        $db->prepare("UPDATE folder_posters SET match_attempts = :a WHERE rowid = :id")->execute([':id' => $rid, ':a' => $curAttempt + 1]);
                    } catch (PDOException $e) {
                        ai_log('DB error (no-title inc): ' . $e->getMessage());
                    }
                }
            }
        }

        $totalFound += $found;
        $totalProcessed += count($names);
        ai_log('SCAN | dir=' . basename($dir) . ' matched=' . $found . '/' . count($names));
    }

    // Auto-verify: entries in same dir with same tmdb_id (>3 = clearly same show)
    // Auto-verify : seulement les entrées avec un score minimum de 50 (exclut les matchs très faibles à 40)
    $unverified = $dbRead->query("SELECT path, tmdb_id FROM folder_posters WHERE poster_url IS NOT NULL AND poster_url != '__none__' AND verified >= 50 AND verified <= 60")->fetchAll();
    $byDirTmdb = [];
    foreach ($unverified as $row) {
        $dir = dirname($row['path']);
        $tid = $row['tmdb_id'] ?? 0;
        if ($tid) $byDirTmdb[$dir][$tid][] = $row['path'];
    }
    $autoVerified = 0;
    foreach ($byDirTmdb as $dir => $groups) {
        foreach ($groups as $tid => $paths) {
            if (count($paths) > 3) {
                foreach ($paths as $p) {
                    try {
                        $db->prepare("UPDATE folder_posters SET verified = 70 WHERE path = :p")->execute([':p' => $p]);
                        $autoVerified++;
                    } catch (PDOException $e) {
                        ai_log('DB error (auto-verify): ' . $e->getMessage());
                    }
                }
            }
        }
    }
    if ($autoVerified > 0) ai_log('AUTO-VERIFY | ' . $autoVerified . ' entries (>3 same tmdb_id in same dir)');

    // Propagate: if a parent folder is matched, apply its poster to unmatched children
    // Use $db (writer) to see current verified scores — $dbRead has stale WAL snapshot
    $propagated = 0;
    $parentRows = $db->query("SELECT path, poster_url, tmdb_id, title, overview, tmdb_year, tmdb_type, tmdb_rating FROM folder_posters WHERE poster_url IS NOT NULL AND poster_url != '__none__' AND verified >= 60")->fetchAll();
    $parentMap = [];
    foreach ($parentRows as $pr) {
        $parentMap[$pr['path']] = $pr;
    }
    // Use writer connection ($db) for propagation reads — $dbRead may have a stale WAL snapshot
    // and miss entries that were just matched in this same pass, causing propagation to overwrite
    // good matches with weaker parent matches.
    // Also include children with very weak matches (verified <= 40) — they may have been corrected
    // by a parent manual fix and should inherit the better match.
    $stillPending = $db->query("SELECT path FROM folder_posters WHERE poster_url IS NULL OR (verified <= 40 AND verified >= 0)")->fetchAll(PDO::FETCH_COLUMN);

    foreach ($stillPending as $childPath) {
        $parentPath = dirname($childPath);
        if (isset($parentMap[$parentPath])) {
            $p = $parentMap[$parentPath];
            try {
                // Propagate to entries with no poster OR very weak matches (verified <= 40)
                // Don't overwrite entries that have a different tmdb_id (direct match, even weak)
                $stmt = $db->prepare("UPDATE folder_posters SET poster_url = ?, tmdb_id = ?, title = ?, overview = ?, tmdb_year = ?, tmdb_type = ?, tmdb_rating = ?, verified = 60, ia_checked = 1, updated_at = datetime('now') WHERE path = ? AND (poster_url IS NULL OR (verified <= 40 AND verified >= 0 AND (tmdb_id IS NULL OR tmdb_id = 0 OR tmdb_id = ?)))");
                $stmt->execute([$p['poster_url'], $p['tmdb_id'], $p['title'], $p['overview'], $p['tmdb_year'], $p['tmdb_type'], $p['tmdb_rating'] ?? null, $childPath, $p['tmdb_id']]);
                if ($stmt->rowCount() > 0) $propagated++;
            } catch (PDOException $e) {
                ai_log('DB error (propagate): ' . $e->getMessage());
            }
        }
    }

    if ($propagated > 0) ai_log('PROPAGATE | ' . $propagated . ' entries inherited from parent folder');

    ai_log('SCAN done | matched=' . $totalFound . '/' . $totalProcessed . ' auto_verified=' . $autoVerified . ' propagated=' . $propagated);
    tmdb_telemetry('scan_iteration', [
        'pending'       => $pendingCount,
        'processed'     => $totalProcessed,
        'matched'       => $totalFound,
        'auto_verified' => $autoVerified,
        'propagated'    => $propagated,
    ]);

} while (true); // loop until no more pending entries

// ── Final propagation pass (runs even when nothing was pending) ──
// Use $db (writer) to get current state — $dbRead may have stale WAL snapshot
$parentRows = $db->query("SELECT path, poster_url, tmdb_id, title, overview, tmdb_year, tmdb_type, tmdb_rating FROM folder_posters WHERE poster_url IS NOT NULL AND poster_url != '__none__' AND verified >= 60")->fetchAll();
$parentMap = [];
foreach ($parentRows as $pr) $parentMap[$pr['path']] = $pr;
$stillPending = $db->query("SELECT path FROM folder_posters WHERE poster_url IS NULL OR (verified <= 40 AND verified >= 0)")->fetchAll(PDO::FETCH_COLUMN);
$finalPropagated = 0;
foreach ($stillPending as $childPath) {
    $parentPath = dirname($childPath);
    if (isset($parentMap[$parentPath])) {
        $p = $parentMap[$parentPath];
        try {
            $db->prepare("UPDATE folder_posters SET poster_url = ?, tmdb_id = ?, title = ?, overview = ?, tmdb_year = ?, tmdb_type = ?, tmdb_rating = ?, verified = 60, ia_checked = 1, updated_at = datetime('now') WHERE path = ? AND (poster_url IS NULL OR (verified <= 40 AND verified >= 0 AND (tmdb_id IS NULL OR tmdb_id = 0 OR tmdb_id = ?)))")
               ->execute([$p['poster_url'], $p['tmdb_id'], $p['title'], $p['overview'], $p['tmdb_year'], $p['tmdb_type'], $p['tmdb_rating'] ?? null, $childPath, $p['tmdb_id']]);
            $finalPropagated++;
        } catch (PDOException $e) {}
    }
}
if ($finalPropagated > 0) ai_log('FINAL PROPAGATE | ' . $finalPropagated . ' entries inherited from parent folder');

// ── Season/Saga poster lookup (runs once after all matching is done) ──
// For TV entries with season-numbered or saga/arc subfolders, fetch season-specific poster from TMDB
$seasonUpdated = 0;
// Use $db (writer) to see entries propagated earlier in this run — $dbRead has stale WAL snapshot
$seasonRows = $db->query("
    SELECT fp.path, fp.tmdb_id, fp.poster_url
    FROM folder_posters fp
    WHERE fp.tmdb_type = 'tv' AND fp.tmdb_id IS NOT NULL AND fp.poster_url IS NOT NULL AND fp.poster_url != '__none__'
")->fetchAll();

// Cache TMDB season lists per tmdb_id to avoid redundant API calls
$tmdbSeasonCache = [];

foreach ($seasonRows as $sr) {
    $dirPath = $sr['path'];
    if (!is_dir($dirPath)) continue;
    $children = @scandir($dirPath);
    if (!$children) continue;

    foreach ($children as $child) {
        if ($child[0] === '.' || !is_dir($dirPath . '/' . $child)) continue;

        // Extract season number from folder name (classic patterns)
        $seasonNum = null;
        $sagaNum = null;
        $sagaName = null;
        if (preg_match('/(?:^|[\s._\-])S(\d{1,2})(?:[\s._\-]|$)/i', $child, $m)) {
            $seasonNum = (int)$m[1];
        } elseif (preg_match('/(?:saison|season)\s*(\d+)/i', $child, $m)) {
            $seasonNum = (int)$m[1];
        } elseif (preg_match('/(?:saga|arc|part|partie)\s*(\d+)(?:\s*[-–:]\s*(.+))?/i', $child, $m)) {
            // Saga/Arc pattern: "Saga 03 - Skypiea", "Arc 1 - East Blue", "Part 2"
            $sagaNum = (int)$m[1];
            $sagaName = isset($m[2]) ? trim($m[2]) : null;
        } elseif (preg_match('/(?:saga|arc|part|partie)\s*[-–:]\s*(.+)/i', $child, $m)) {
            // Named saga without number: "Arc Skypiea", "Saga Alabasta"
            $sagaName = trim($m[1]);
        }

        if ($seasonNum === null && !isset($sagaNum) && $sagaName === null) continue;

        $childPath = realpath($dirPath . '/' . $child) ?: ($dirPath . '/' . $child);

        // Check if this child is in DB with the same tmdb_id as parent
        $childRow = $db->prepare("SELECT poster_url FROM folder_posters WHERE path = ? AND tmdb_id = ?");
        $childRow->execute([$childPath, $sr['tmdb_id']]);
        $existing = $childRow->fetch();
        // Else the UPDATE below fails (stale snapshot) if anyone wrote during the HTTP call.
        $childRow->closeCursor();
        if (!$existing) continue;

        // For saga/arc folders, resolve to TMDB season number via name matching
        if ($seasonNum === null && (isset($sagaNum) || $sagaName !== null)) {
            $tmdbId = $sr['tmdb_id'];
            if (!isset($tmdbSeasonCache[$tmdbId])) {
                $showUrl = "https://api.themoviedb.org/3/tv/{$tmdbId}?api_key={$TMDB_API_KEY}&language=fr";
                $showData = tmdb_fetch($showUrl, $ctx);
                usleep(50000);
                $tmdbSeasonCache[$tmdbId] = $showData['seasons'] ?? [];
            }
            $tmdbSeasons = $tmdbSeasonCache[$tmdbId];

            // Try name similarity matching first
            if ($sagaName) {
                $bestSim = 0;
                $bestSeason = null;
                $normSaga = mb_strtolower($sagaName);
                foreach ($tmdbSeasons as $ts) {
                    $tsName = mb_strtolower($ts['name'] ?? '');
                    if ($tsName === '') continue;
                    similar_text($normSaga, $tsName, $pct);
                    if ($pct > $bestSim && $pct > 40) {
                        $bestSim = $pct;
                        $bestSeason = $ts['season_number'];
                    }
                }
                if ($bestSeason !== null) {
                    $seasonNum = $bestSeason;
                    ai_log('SAGA->SEASON | "' . $child . '" matched to season ' . $seasonNum . ' by name (sim=' . round($bestSim) . '%)');
                }
            }

            // Fallback: sequential mapping (Saga 1 → Season 1, etc.)
            if ($seasonNum === null && isset($sagaNum)) {
                // Filter out specials (season 0)
                $realSeasons = array_filter($tmdbSeasons, fn($s) => ($s['season_number'] ?? 0) > 0);
                if ($sagaNum <= count($realSeasons)) {
                    $seasonNum = $sagaNum;
                    ai_log('SAGA->SEASON | "' . $child . '" sequential fallback to season ' . $seasonNum);
                }
            }

            if ($seasonNum === null) {
                // Saga non résolue → garder le poster parent (déjà propagé)
                ai_log('SAGA skip | "' . $child . '" could not resolve to season, keeping parent poster');
                continue;
            }
        }

        // Fetch season-specific poster from TMDB
        $seasonUrl = "https://api.themoviedb.org/3/tv/{$sr['tmdb_id']}/season/{$seasonNum}?api_key={$TMDB_API_KEY}&language=fr";
        $seasonData = tmdb_fetch($seasonUrl, $ctx);
        usleep(50000); // rate limit

        if ($seasonData && !empty($seasonData['poster_path'])) {
            $seasonPoster = 'https://image.tmdb.org/t/p/w300' . $seasonData['poster_path'];
            if ($seasonPoster !== $existing['poster_url']) {
                try {
                    $db->prepare("UPDATE folder_posters SET poster_url = ?, updated_at = datetime('now') WHERE path = ?")
                       ->execute([$seasonPoster, $childPath]);
                    $seasonUpdated++;
                } catch (PDOException $e) {
                    ai_log('DB error (season poster): ' . $e->getMessage());
                }
            }
        }
    }
}
if ($seasonUpdated > 0) ai_log('SEASON | ' . $seasonUpdated . ' entries got season-specific poster (incl. saga/arc)');

// ── GC: remove entries for paths that no longer exist ──
// Échantillon aléatoire efficace : offset random dans la table au lieu de ORDER BY RANDOM() (O(n))
$gcTotal = (int)$db->query("SELECT COUNT(*) FROM folder_posters")->fetchColumn();
$gcOffset = $gcTotal > 1000 ? random_int(0, $gcTotal - 1000) : 0;
$gcRows = $db->query("SELECT rowid, path FROM folder_posters LIMIT 1000 OFFSET $gcOffset")->fetchAll();
$gcRemoved = 0;
// Stat the disk first, delete after: no write lock across disk I/O.
$gcDead = [];
foreach ($gcRows as $gr) {
    // Nearest existing ancestor not traversable (0700 home): a failed stat does not mean the folder is gone.
    $anc = dirname($gr['path']);
    while ($anc !== '/' && !file_exists($anc)) $anc = dirname($anc);
    if (!is_executable($anc)) continue;
    if (!is_link($gr['path']) && !file_exists($gr['path'])) $gcDead[] = $gr['rowid'];
}
$db->beginTransaction();
foreach ($gcDead as $gcRowId) {
    $db->prepare("DELETE FROM folder_posters WHERE rowid = ?")->execute([$gcRowId]);
    $gcRemoved++;
}
$db->commit();
if ($gcRemoved > 0) ai_log('GC | removed ' . $gcRemoved . ' orphan entries');
tmdb_telemetry('worker_done', [
    'gc_removed'      => $gcRemoved,
    'final_propagated' => $finalPropagated ?? 0,
    'season_updated'  => $seasonUpdated ?? 0,
]);

// ── TTL refresh : rafraîchir les entries verified < 100 anciennes ──
// Permet à TMDB de mettre à jour overview/rating sur les entries existantes.
// On limite à un petit batch par run pour ne pas spammer l'API.
// Les choix humains (verified=100) sont sacrés : jamais touchés.
$refreshDays   = defined('TMDB_REFRESH_DAYS')   ? (int)TMDB_REFRESH_DAYS   : 7;
$refreshBatch  = defined('TMDB_REFRESH_BATCH')  ? (int)TMDB_REFRESH_BATCH  : 5;
$refreshUpdated = 0;
if ($refreshDays > 0 && $refreshBatch > 0) {
    $cutoff = date('Y-m-d H:i:s', time() - $refreshDays * 86400);
    $staleRows = $dbRead->prepare("
        SELECT path, tmdb_id, tmdb_type
        FROM folder_posters
        WHERE poster_url IS NOT NULL
          AND poster_url != '__none__'
          AND verified < 100
          AND tmdb_id IS NOT NULL
          AND tmdb_type IN ('tv', 'movie')
          AND updated_at < :cutoff
        ORDER BY updated_at ASC
        LIMIT :limit
    ");
    $staleRows->bindValue(':cutoff', $cutoff);
    $staleRows->bindValue(':limit', $refreshBatch, PDO::PARAM_INT);
    $staleRows->execute();
    $stale = $staleRows->fetchAll();
    if (!empty($stale)) {
        ai_log('REFRESH start | candidates=' . count($stale) . ' cutoff=' . $cutoff);
        foreach ($stale as $sr) {
            $endpoint = $sr['tmdb_type'] === 'tv' ? 'tv' : 'movie';
            $url = "https://api.themoviedb.org/3/{$endpoint}/{$sr['tmdb_id']}?api_key={$TMDB_API_KEY}&language=fr";
            // Pas de cache : on veut la donnée fraîche depuis TMDB
            $data = tmdb_fetch($url);
            if (!$data) {
                // Touch updated_at quand même pour ne pas re-trier la même entry à chaque run
                @$db->prepare("UPDATE folder_posters SET updated_at = datetime('now') WHERE path = :p")->execute([':p' => $sr['path']]);
                continue;
            }
            $newOverview = $data['overview'] ?? null;
            $newRating   = isset($data['vote_average']) ? round((float)$data['vote_average'], 1) : null;
            $newPoster   = !empty($data['poster_path']) ? 'https://image.tmdb.org/t/p/w300' . $data['poster_path'] : null;
            try {
                // N'écrase poster que si TMDB en fournit un, et seulement pour entries non-verified
                $sql = "UPDATE folder_posters SET overview = :o, tmdb_rating = :r, updated_at = datetime('now')";
                $params = [':o' => $newOverview, ':r' => $newRating, ':p' => $sr['path']];
                if ($newPoster !== null) {
                    $sql .= ", poster_url = :u";
                    $params[':u'] = $newPoster;
                }
                $sql .= " WHERE path = :p AND verified < 100";
                $db->prepare($sql)->execute($params);
                $refreshUpdated++;
            } catch (PDOException $e) {
                ai_log('REFRESH error | ' . $sr['path'] . ' → ' . $e->getMessage());
            }
        }
        ai_log('REFRESH done | updated=' . $refreshUpdated . '/' . count($stale));
        tmdb_telemetry('refresh_done', [
            'candidates' => count($stale),
            'updated'    => $refreshUpdated,
            'days_ttl'   => $refreshDays,
        ]);
    }
}

// ── Pas de vidéo, pas d'affiche : contrôle des lignes écrites pendant ce passage (propagation comprise) ──
try { $nSweep = sb_purge_sans_video($db, $dbRead, $sbRunStart, false); if ($nSweep) ai_log("NO-VIDEO | $nSweep affiches retirées"); }
catch (Exception $e) { ai_log('NO-VIDEO error: ' . $e->getMessage()); }

// ── Checkpoint WAL + backup DB after scan ──
// Ensures the backup captures the post-scan state, not the pre-scan NULL state.
try { $db->exec('PRAGMA wal_checkpoint(PASSIVE)'); } catch (PDOException $e) { ai_log('CHECKPOINT skip: ' . $e->getMessage()); }
$dbFile = DB_PATH;
$backupFile = dirname($dbFile) . '/share.db.bak';
if (filesize($dbFile) > 4096) {
    @copy($dbFile, $backupFile);
    ai_log('BACKUP updated after scan');
}

// ── Helpers ──

/**
 * Vrai s'il existe au moins un fichier vidéo dans $path (fichier) ou sous lui (jusqu'à $depth niveaux).
 * Au-delà de 5000 entrées on ne conclut pas et on répond vrai (prudence : la recherche normale se fait).
 */
function sb_has_video_below(string $path, int $depth = 4): bool {
    static $EXT = ['mp4','mkv','avi','m4v','mov','wmv','flv','webm','ts','m2ts','mpg','mpeg'];
    if (is_file($path)) return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $EXT, true);
    if (!is_dir($path)) return true; // disparu ou illisible : on ne décide pas ici
    $budget = 5000;
    $stack = [[$path, 0]];
    while ($stack) {
        [$d, $lvl] = array_pop($stack);
        $items = @scandir($d, SCANDIR_SORT_NONE);
        if ($items === false) continue;
        foreach ($items as $it) {
            if ($it[0] === '.') continue;
            if (--$budget < 0) return true;
            $full = $d . '/' . $it;
            if (is_dir($full)) { if ($lvl < $depth) $stack[] = [$full, $lvl + 1]; continue; }
            if (in_array(strtolower(pathinfo($it, PATHINFO_EXTENSION)), $EXT, true)) return true;
        }
    }
    return false;
}

/** Passe à __none__ les affiches (verified < 100) de dossiers sans vidéo ; $since limite aux lignes écrites depuis. */
function sb_purge_sans_video(PDO $db, PDO $dbRead, ?string $since, bool $dry): int {
    $sql = "SELECT rowid, path FROM folder_posters WHERE (poster_url IS NULL OR poster_url != '__none__') AND (verified IS NULL OR verified < 100)";
    if ($since !== null) $sql .= " AND updated_at >= " . $dbRead->quote($since);
    $n = 0;
    foreach ($dbRead->query($sql)->fetchAll() as $r) {
        if (sb_has_video_below($r['path'])) continue;
        $n++;
        if ($dry) continue;
        $db->prepare("UPDATE folder_posters SET poster_url = '__none__', match_attempts = 3, updated_at = datetime('now') WHERE rowid = :id AND (verified IS NULL OR verified < 100)")->execute([':id' => $r['rowid']]);
    }
    return $n;
}

/**
 * Multi-source search for studio artwork (collections > wikimedia > company)
 * Returns best match with poster URL or null
 */
function find_studio_artwork(string $studioName, string $apiKey, $ctx): ?array {
    $query = urlencode($studioName);

    // 1. Try TMDB Collections (best artwork quality)
    $collUrl = "https://api.themoviedb.org/3/search/collection?api_key={$apiKey}&query={$query}&language=fr&page=1";
    $collResult = tmdb_fetch($collUrl, $ctx);
    if ($collResult && !empty($collResult['results'])) {
        foreach ($collResult['results'] as $r) {
            if (!empty($r['poster_path'])) {
                return [
                    'poster' => 'https://image.tmdb.org/t/p/w300' . $r['poster_path'],
                    'id' => $r['id'] ?? 0,
                    'title' => $r['name'] ?? $studioName,
                    'overview' => $r['overview'] ?? null,
                    'type' => 'collection',
                ];
            }
        }
    }

    // 2. Try Wikimedia Commons (high-quality logos)
    $wikiResult = find_wikimedia_logo($studioName, $ctx);
    if ($wikiResult) return $wikiResult;

    // 3. Fallback to TMDB Company (logo only, often landscape format)
    $compUrl = "https://api.themoviedb.org/3/search/company?api_key={$apiKey}&query={$query}&page=1";
    $compResult = tmdb_fetch($compUrl, $ctx);
    if ($compResult && !empty($compResult['results'])) {
        foreach ($compResult['results'] as $c) {
            if (!empty($c['logo_path'])) {
                return [
                    'poster' => 'https://image.tmdb.org/t/p/w300' . $c['logo_path'],
                    'id' => $c['id'] ?? 0,
                    'title' => $c['name'] ?? $studioName,
                    'overview' => null,
                    'type' => 'company',
                ];
            }
        }
    }

    return null;
}

/**
 * Search Wikimedia Commons for studio logo
 * Returns first suitable result or null
 */
function find_wikimedia_logo(string $studioName, $ctx): ?array {
    $searchQuery = urlencode($studioName . ' logo');
    $searchUrl = "https://commons.wikimedia.org/w/api.php?action=query&list=search&srsearch={$searchQuery}&srnamespace=6&format=json&srlimit=3";

    $searchResp = @file_get_contents($searchUrl, false, $ctx);
    $searchData = $searchResp ? json_decode($searchResp, true) : null;

    if (!$searchData || empty($searchData['query']['search'])) {
        return null;
    }

    // Try to get first suitable image
    foreach ($searchData['query']['search'] as $item) {
        $title = $item['title'] ?? '';
        if (!$title) continue;

        $infoUrl = "https://commons.wikimedia.org/w/api.php?action=query&titles=" . urlencode($title) . "&prop=imageinfo&iiprop=url|size&format=json";
        $infoResp = @file_get_contents($infoUrl, false, $ctx);
        $infoData = $infoResp ? json_decode($infoResp, true) : null;

        if (!$infoData || empty($infoData['query']['pages'])) continue;

        $page = reset($infoData['query']['pages']);
        if (empty($page['imageinfo'][0]['url'])) continue;

        $imageUrl = $page['imageinfo'][0]['url'];
        $width = $page['imageinfo'][0]['width'] ?? 0;
        $height = $page['imageinfo'][0]['height'] ?? 0;

        // Skip tiny images or very wide landscape logos
        if ($width < 200 || $height < 100) continue;
        if ($width > 0 && $height > 0 && ($width / $height) > 3) continue;

        return [
            'poster' => $imageUrl,
            'id' => 0,
            'title' => $studioName . ' (Wikimedia)',
            'overview' => 'Logo depuis Wikimedia Commons',
            'type' => 'wikimedia',
        ];
    }

    return null;
}

function ai_log(string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
    if (function_exists('poster_log')) poster_log($msg);
}

/**
 * Telemetry worker structurée (JSONL) — pour analyse post-mortem.
 * Écrit dans data/tmdb-telemetry.log (rotation auto 5MB × 3 backups).
 *
 * Events typiques :
 *   {event:"match", path, query, candidates:N, score:N, verified:N, ms}
 *   {event:"miss",  path, query, attempts:N}
 *   {event:"refresh", path, tmdb_id, success:bool, ms}
 *   {event:"phase_done", phase, processed, matched, ms}
 */
function tmdb_telemetry(string $event, array $data = []): void {
    if (!defined('STREAM_LOG') || !STREAM_LOG) return;
    $payload = array_merge(['ts' => date('c'), 'event' => $event], $data);
    $logFile = dirname(STREAM_LOG) . '/tmdb-telemetry.log';
    // Rotation simple : > 5 MB → renommer en .1, .2, .3 puis truncate
    if (@filesize($logFile) > 5 * 1024 * 1024) {
        @rename($logFile . '.2', $logFile . '.3');
        @rename($logFile . '.1', $logFile . '.2');
        @rename($logFile, $logFile . '.1');
    }
    $line = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}
