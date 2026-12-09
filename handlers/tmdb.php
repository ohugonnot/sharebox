<?php
/**
 * TMDB poster search & cache handler.
 * Endpoints:
 *   ?posters=1           → JSON map {folderName: posterUrl} for all subfolders
 *   ?tmdb_search=Name    → JSON array of TMDB results for manual selection
 *   ?tmdb_set (POST)     → Save a poster choice: {folder, poster_url, tmdb_id, title}
 */
header('Content-Type: application/json; charset=utf-8');

$apiKey = defined('TMDB_API_KEY') ? TMDB_API_KEY : '';
if (!$apiKey) {
    echo json_encode(['error' => 'TMDB_API_KEY not configured']);
    exit;
}

// Rate limit pour les endpoints qui appellent des API externes (tmdb_search, web_search)
// ?posters et ?tmdb_set sont exemptés (pas d'appel API ou action ponctuelle)
if (isset($_GET['tmdb_search']) || isset($_GET['web_search'])) {
    $rlFile = '/tmp/sharebox_rl_' . md5($_SERVER['REMOTE_ADDR'] ?? '') . '.json';
    $rlFp = @fopen($rlFile, 'c+');
    if ($rlFp && flock($rlFp, LOCK_EX)) {
        $rlData = @json_decode(@stream_get_contents($rlFp), true) ?: ['ts' => 0, 'n' => 0];
        $now = time();
        if ($now - $rlData['ts'] > 60) { $rlData = ['ts' => $now, 'n' => 0]; }
        $rlData['n']++;
        ftruncate($rlFp, 0);
        rewind($rlFp);
        fwrite($rlFp, json_encode($rlData));
        flock($rlFp, LOCK_UN);
        fclose($rlFp);
        if ($rlData['n'] > 15) {
            http_response_code(429);
            echo json_encode(['error' => 'rate limit exceeded']);
            exit;
        }
    }
}

// ── Batch poster lookup for all subfolders ──
// On cherche des posters TMDB pour chaque sous-dossier dont le nom ressemble à un titre
// de film/série. On skip les noms d'organisation (Season, Saison, OVA, Bonus, Extras...).
if (isset($_GET['posters'])) {
    if (!is_dir($resolvedPath)) { echo '{}'; exit; }
    poster_log('POSTERS request | ' . basename($resolvedPath) . ' | path=' . $resolvedPath);

    // Noms de dossiers qui ne sont PAS des titres de média → pas de fetch TMDB
    $skipPattern = '/^(season\s*\d|saison\s*\d|s\d+e?\d*|vol\s*\d+|part\s*\d+|tome\s*\d+'
        . '|ova|oav|bonus|extras?|special|specials|featurettes?|behind.the.scenes|deleted.scenes'
        . '|interviews?|trailers?|nc|op|ed|ost|soundtrack|subs?|subtitles?|vostfr|vf|multi'
        . '|disc\s*\d|cd\s*\d|dvd|blu-?ray|\d{1,2}$'
        . '|covers?|images?|photos?|samples?|nfo'
        . '|wii|wiiu|switch|nds|3ds|cia|gba|n64|snes|nes|psp|ps[1-4]|xbox'
        . '|bdmv|clipinf|playlist|stream$|meta|backup|certificate'
        . ')/iu';
    // Sous-ensemble du skipPattern : dossiers de saison (on peut leur trouver un poster TMDB via le parent)
    // Matche les dossiers saison/saga avec OU sans numéro : "Season 2", "Arc - East Blue", "Saga Alabasta"
    $seasonPattern = '/(?:^|\b)(?:season|saison|saga|arc|part(?:ie)?)[\s._-]*(\d+)?|^S(\d+)$/i';

    $result = [];

    // Watch history : chemins vus par l'user courant
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $watchUser = $_SESSION['sharebox_user'] ?? null;
    $watchedPaths = [];
    if ($watchUser) {
        $wStmt = $db->prepare("SELECT path FROM watch_history WHERE user = :u");
        $wStmt->execute([':u' => $watchUser]);
        $watchedPaths = array_flip($wStmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $items = scandir($resolvedPath);
    $folders = [];
    foreach ($items as $item) {
        if ($item[0] === '.' || !is_dir($resolvedPath . '/' . $item)) continue;
        $folders[] = $item;
    }

    // Don't bail early if this is a movies folder (video files need poster fetch too)
    $stmtTypeEarly = $db->prepare("SELECT folder_type FROM folder_posters WHERE path = :p");
    $stmtTypeEarly->execute([':p' => $resolvedPath]);
    $typeRowEarly = $stmtTypeEarly->fetch();
    $isMoviesEarly = ($typeRowEarly && ($typeRowEarly['folder_type'] ?? 'series') === 'movies');
    if (empty($folders) && !$isMoviesEarly) { echo json_encode(['posters' => [], 'pending' => 0]); exit; }

    // ── Season subfolders : poster via parent tmdb_id + /tv/{id}/season/{n} ──
    // Le dossier parent (= $resolvedPath) doit avoir un tmdb_id en cache
    $parentTmdbId = null;
    $stmtParent = $db->prepare("SELECT tmdb_id FROM folder_posters WHERE path = :p AND tmdb_id IS NOT NULL");
    $stmtParent->execute([':p' => $resolvedPath]);
    $parentRow = $stmtParent->fetch();
    if ($parentRow) $parentTmdbId = (int)$parentRow['tmdb_id'];
    poster_log('POSTERS scan | folders=' . count($folders) . ' parentTmdbId=' . ($parentTmdbId ?: 'none'));

    $seasonFolders = []; // folders handled as seasons (excluded from normal flow)
    if ($parentTmdbId) {
        foreach ($folders as $f) {
            if (preg_match($seasonPattern, $f, $m)) {
                $seasonNum = !empty($m[1]) ? (int)$m[1] : (!empty($m[2]) ? (int)$m[2] : 0);
                $fullPath = $resolvedPath . '/' . $f;
                // Check cache — si le tmdb_id matche le parent, c'est un vrai poster de saison
                // Sinon c'est un vieux match foireux (ex: "S01" → série chinoise) → re-fetch
                $stmt = $db->prepare("SELECT poster_url, overview, tmdb_id, verified, ia_checked FROM folder_posters WHERE path = :p");
                $stmt->execute([':p' => $fullPath]);
                $row = $stmt->fetch();
                // Respecter les matchs existants (verified > 0) même si tmdb_id != parent — un match direct
                // vaut mieux qu'un héritage de saison depuis un parent potentiellement faux
                if ($row && $row['poster_url'] && $row['poster_url'] !== '__none__' && (int)($row['verified'] ?? 0) > 0 && (int)($row['tmdb_id'] ?? 0) !== $parentTmdbId) {
                    $result[$f] = ['poster' => $row['poster_url'], 'confidence' => (int)($row['verified'] ?? 0)];
                    if ($row['overview']) $result[$f]['overview'] = $row['overview'];
                    $seasonFolders[] = $f;
                    continue;
                }
                if ($row && (int)($row['tmdb_id'] ?? 0) === $parentTmdbId) {
                    if ($row['poster_url'] === '__none__') {
                        $result[$f] = ['hidden' => true];
                    } elseif ($row['poster_url']) {
                        $result[$f] = ['poster' => $row['poster_url'], 'confidence' => (int)($row['verified'] ?? 0)];
                        if ($row['overview']) $result[$f]['overview'] = $row['overview'];
                    }
                    $seasonFolders[] = $f;
                    continue;
                }
                // Insert for worker — avoid synchronous TMDB API calls in web request
                poster_log('SEASON pending | ' . $f . ' num=' . $seasonNum . ' parentId=' . $parentTmdbId);
                try {
                    $db->prepare("INSERT INTO folder_posters (path) VALUES (:p) ON CONFLICT(path) DO NOTHING")->execute([':p' => $fullPath]);
                } catch (PDOException $e) {}
                $seasonFolders[] = $f;
            }
        }
    }

    // ── Phase 1 : séparer cached / uncached ──
    $cached = [];
    $uncached = [];
    // Track poster URLs to detect duplicates (e.g. 170 episodes with same poster)
    $posterCount = []; // poster_url => count

    // Filter eligible folders first (skip seasons + skipPattern), then batch-query DB
    $eligibleFolders = [];
    foreach ($folders as $f) {
        if (in_array($f, $seasonFolders, true) || preg_match($skipPattern, $f)) continue;
        $eligibleFolders[] = $f;
    }

    $folderDbRows = [];
    if (!empty($eligibleFolders)) {
        $folderPaths = array_map(fn($f) => realpath($resolvedPath . '/' . $f) ?: ($resolvedPath . '/' . $f), $eligibleFolders);
        $ph = implode(',', array_fill(0, count($folderPaths), '?'));
        $stmt = $db->prepare("SELECT path, poster_url, overview, verified, tmdb_year, tmdb_rating, ia_checked, title FROM folder_posters WHERE path IN ($ph)");
        $stmt->execute($folderPaths);
        foreach ($stmt->fetchAll() as $row) {
            $folderDbRows[$row['path']] = $row;
        }
    }

    $hiddenCount = 0; $posterHitCount = 0; $pendingCount = 0;
    foreach ($eligibleFolders as $f) {
        $fullPath = realpath($resolvedPath . '/' . $f) ?: ($resolvedPath . '/' . $f);
        $row = $folderDbRows[$fullPath] ?? null;
        if ($row) {
            if ($row['poster_url'] === '__none__') {
                $cached[$f] = ['hidden' => true];
                $hiddenCount++;
            } elseif ($row['poster_url']) {
                $cached[$f] = ['poster' => $row['poster_url']];
                if (!empty($row['title'])) $cached[$f]['title'] = $row['title'];
                if ($row['overview']) $cached[$f]['overview'] = $row['overview'];
                if ($row['tmdb_year']) $cached[$f]['year'] = $row['tmdb_year'];
                if ($row['tmdb_rating'] > 0) $cached[$f]['rating'] = (float)$row['tmdb_rating'];
                if (isset($watchedPaths[$fullPath])) $cached[$f]['watched'] = true;
                $posterCount[$row['poster_url']] = ($posterCount[$row['poster_url']] ?? 0) + 1;
                $posterHitCount++;
            } elseif ((int)($row['verified'] ?? 0) === -1) {
                // poster_url NULL + verified=-1 → user requested AI recheck
                $cached[$f] = ['pending_ai' => true];
                $pendingCount++;
            }
            // poster_url NULL + verified=0 → déjà cherché, pas trouvé. Le cron IA s'en charge.
        } else {
            $uncached[] = $f;
        }
    }
    poster_log('POSTERS cache | eligible=' . count($eligibleFolders) . ' cached=' . $posterHitCount . ' hidden=' . $hiddenCount . ' pending_ai=' . $pendingCount . ' uncached=' . count($uncached) . ' seasons=' . count($seasonFolders));

    $result = array_merge($result, $cached);

    // ── INSERT all uncached folders as NULL (no TMDB calls, instant) ──
    // Skip folders too close to BASE_PATH (e.g. user home dirs at depth 1)
    $minDepth = defined('TMDB_MIN_DEPTH') ? (int)TMDB_MIN_DEPTH : 0;
    if (!empty($uncached)) {
        $baseTrim = rtrim(BASE_PATH, '/');
        try { $db->beginTransaction(); } catch (PDOException $e) {}
        foreach ($uncached as $f) {
            $fullPath = realpath($resolvedPath . '/' . $f) ?: ($resolvedPath . '/' . $f);
            // Depth = number of path segments below BASE_PATH
            $rel = ltrim(str_replace($baseTrim, '', $fullPath), '/');
            $depth = substr_count($rel, '/') + 1;
            if ($depth < $minDepth) continue;
            try {
                $db->prepare("INSERT OR IGNORE INTO folder_posters (path) VALUES (:p)")->execute([':p' => $fullPath]);
            } catch (PDOException $e) {}
        }
        try { $db->commit(); } catch (PDOException $e) {}
    }

    // ── Video file posters (movies-type folders) — DB read only ──
    $stmtType = $db->prepare("SELECT folder_type FROM folder_posters WHERE path = :p");
    $stmtType->execute([':p' => $resolvedPath]);
    $typeRow = $stmtType->fetch();
    $isMovies = ($typeRow && ($typeRow['folder_type'] ?? 'series') === 'movies');


    if ($isMovies) {
        $videoExts = ['mp4','mkv','avi','m4v','mov','wmv','flv','webm','ts','m2ts','mpg','mpeg'];
        $videoFiles = [];
        foreach ($items as $item) {
            if ($item[0] === '.' || is_dir($resolvedPath . '/' . $item)) continue;
            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
            if (in_array($ext, $videoExts, true)) $videoFiles[] = $item;
        }

        // Batch query DB
        $videoPaths = array_map(fn($vf) => $resolvedPath . '/' . $vf, $videoFiles);
        $videoDbRows = [];
        if (!empty($videoPaths)) {
            $ph = implode(',', array_fill(0, count($videoPaths), '?'));
            $stmt = $db->prepare("SELECT path, poster_url, overview, verified, tmdb_year, tmdb_rating FROM folder_posters WHERE path IN ($ph)");
            $stmt->execute($videoPaths);
            foreach ($stmt->fetchAll() as $row) $videoDbRows[$row['path']] = $row;
        }

        $videoUncached = [];
        foreach ($videoFiles as $vf) {
            $fullPath = $resolvedPath . '/' . $vf;
            $row = $videoDbRows[$fullPath] ?? null;
            if ($row) {
                if ($row['poster_url'] === '__none__') {
                    $result[$vf] = ['hidden' => true];
                } elseif ($row['poster_url']) {
                    $result[$vf] = ['poster' => $row['poster_url'], 'confidence' => (int)($row['verified'] ?? 0)];
                    if ($row['overview']) $result[$vf]['overview'] = $row['overview'];
                    if ($row['tmdb_year']) $result[$vf]['year'] = $row['tmdb_year'];
                    if ($row['tmdb_rating'] > 0) $result[$vf]['rating'] = (float)$row['tmdb_rating'];
                    if (isset($watchedPaths[$fullPath])) $result[$vf]['watched'] = true;
                } elseif ((int)($row['verified'] ?? 0) === -1) {
                    $result[$vf] = ['pending_ai' => true];
                }
            } else {
                $videoUncached[] = $vf;
            }
        }

        // INSERT all uncached video files as NULL (no TMDB calls)
        if (!empty($videoUncached)) {
            try { $db->beginTransaction(); } catch (PDOException $e) {}
            foreach ($videoUncached as $vf) {
                try {
                    $db->prepare("INSERT OR IGNORE INTO folder_posters (path) VALUES (:p)")
                       ->execute([':p' => $resolvedPath . '/' . $vf]);
                } catch (PDOException $e) {}
            }
            try { $db->commit(); } catch (PDOException $e) {}
        }
    }

    // Count NULLs for JS polling (daemon handles the actual work)
    $stmtNull = $db->prepare("SELECT COUNT(*) FROM folder_posters WHERE path LIKE :prefix AND poster_url IS NULL AND (match_attempts IS NULL OR match_attempts = 0)");
    $stmtNull->execute([':prefix' => $resolvedPath . '/%']);
    $nullCount = (int)$stmtNull->fetchColumn();

    // Ensure worker is running (start if not) — same lock file as the worker
    if ($nullCount > 0) {
        $workerLock = dirname(DB_PATH) . '/sharebox_tmdb_cron.lock';
        @chmod($workerLock, 0666);
        $lockFp = @fopen($workerLock, 'c'); // 'c': create if missing, no truncate
        if ($lockFp && flock($lockFp, LOCK_EX | LOCK_NB)) {
            // Lock acquired = worker not running, start it
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            $scriptPath = realpath(__DIR__ . '/../tools/tmdb-worker.php');
            // find_php_cli() = portable Alpine/Debian (PHP_BINARY pointe sur php-fpm en contexte FPM)
            // /usr/bin/php hardcodé silencieusement KO sur Alpine (php à /usr/local/bin/php)
            exec(escapeshellarg(find_php_cli()) . ' ' . escapeshellarg($scriptPath) . ' >> ' . escapeshellarg(dirname(DB_PATH) . '/tmdb-worker.log') . ' 2>&1 &');
            poster_log('WORKER started by web request');
        } else {
            if ($lockFp) fclose($lockFp);
            poster_log('WORKER already running');
        }
    }

    // Flag posters used 5+ times as duplicates (same poster for many entries = likely wrong match)
    $dupThreshold = 5;
    foreach ($posterCount as $url => $count) {
        if ($count >= $dupThreshold) {
            foreach ($result as &$entry) {
                if (isset($entry['poster']) && $entry['poster'] === $url) {
                    $entry['duplicate'] = true;
                }
            }
            unset($entry);
        }
    }

    $json = json_encode(['posters' => $result, 'pending' => $nullCount], JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        poster_log('JSON ERROR | ' . json_last_error_msg());
        $json = json_encode(['posters' => [], 'pending' => $nullCount]);
    }
    poster_log('POSTERS response | result=' . count($result) . ' pending=' . $nullCount . ' json_len=' . strlen($json));
    header('Content-Length: ' . strlen($json));
    echo $json;
    exit;
}

// ── Search TMDB for a folder name (manual selection) ──
if (isset($_GET['tmdb_search'])) {
    $searchName = trim($_GET['tmdb_search']);
    if (!$searchName) { echo '[]'; exit; }

    $searchType = $_GET['tmdb_type'] ?? 'multi';
    if (!in_array($searchType, ['multi', 'tv', 'movie', 'company'], true)) $searchType = 'multi';
    poster_log('SEARCH manual | query="' . $searchName . '" type=' . $searchType);
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);  // legacy, kept for search_wikimedia_logos
    $results = [];

    // ── Multi-source search for studios/companies ──
    if ($searchType === 'company') {
        // 1. TMDB Collections (often have nice artwork for studio collections)
        $query = urlencode($searchName);
        $collUrl = "https://api.themoviedb.org/3/search/collection?api_key={$apiKey}&query={$query}&language=fr&page=1";
        $collData = tmdb_fetch_cached($collUrl);
        if ($collData && !empty($collData['results'])) {
            foreach (array_slice($collData['results'], 0, 3) as $r) {
                if (empty($r['poster_path'])) continue;
                $results[] = [
                    'id' => $r['id'],
                    'title' => ($r['name'] ?? '?') . ' (Collection)',
                    'year' => '',
                    'type' => 'collection',
                    'poster' => 'https://image.tmdb.org/t/p/w200' . $r['poster_path'],
                    'poster_w300' => 'https://image.tmdb.org/t/p/w300' . $r['poster_path'],
                    'overview' => $r['overview'] ?? '',
                    'rating' => 0,
                ];
            }
        }

        // 2. TMDB Movies/TV (documentaries, branded content)
        $multiUrl = "https://api.themoviedb.org/3/search/multi?api_key={$apiKey}&query={$query}&language=fr&page=1";
        $multiData = tmdb_fetch_cached($multiUrl);
        if ($multiData && !empty($multiData['results'])) {
            foreach (array_slice($multiData['results'], 0, 3) as $r) {
                if (empty($r['poster_path'])) continue;
                $results[] = [
                    'id' => $r['id'],
                    'title' => $r['title'] ?? $r['name'] ?? '?',
                    'year' => substr($r['release_date'] ?? $r['first_air_date'] ?? '', 0, 4),
                    'type' => $r['media_type'] ?? 'movie',
                    'poster' => 'https://image.tmdb.org/t/p/w200' . $r['poster_path'],
                    'poster_w300' => 'https://image.tmdb.org/t/p/w300' . $r['poster_path'],
                    'overview' => $r['overview'] ?? '',
                    'rating' => round((float)($r['vote_average'] ?? 0), 1),
                ];
            }
        }

        // 3. Wikimedia Commons (high-quality logos)
        $wikiResults = search_wikimedia_logos($searchName, $ctx);
        $results = array_merge($results, $wikiResults);

        // 4. TMDB Company (logos, as fallback)
        $compUrl = "https://api.themoviedb.org/3/search/company?api_key={$apiKey}&query={$query}&page=1";
        $compData = tmdb_fetch_cached($compUrl);
        if ($compData && !empty($compData['results'])) {
            foreach (array_slice($compData['results'], 0, 2) as $r) {
                if (empty($r['logo_path'])) continue;
                $results[] = [
                    'id' => $r['id'],
                    'title' => ($r['name'] ?? '?') . ' (Logo)',
                    'year' => $r['origin_country'] ?? '',
                    'type' => 'company',
                    'poster' => 'https://image.tmdb.org/t/p/w200' . $r['logo_path'],
                    'poster_w300' => 'https://image.tmdb.org/t/p/w300' . $r['logo_path'],
                    'overview' => '',
                    'rating' => 0,
                ];
            }
        }

        // Limit total results
        $results = array_slice($results, 0, 12);
    } else {
        // ── Standard TMDB search (multi/tv/movie) ──
        $query = urlencode($searchName);
        $url = "https://api.themoviedb.org/3/search/{$searchType}?api_key={$apiKey}&query={$query}&language=fr&page=1";
        $data = tmdb_fetch_cached($url);

        if ($data && !empty($data['results'])) {
            foreach (array_slice($data['results'], 0, 8) as $r) {
                if (empty($r['poster_path'])) continue;
                $results[] = [
                    'id' => $r['id'],
                    'title' => $r['title'] ?? $r['name'] ?? '?',
                    'year' => substr($r['release_date'] ?? $r['first_air_date'] ?? '', 0, 4),
                    'type' => $r['media_type'] ?? ($searchType === 'multi' ? '?' : $searchType),
                    'poster' => 'https://image.tmdb.org/t/p/w200' . $r['poster_path'],
                    'poster_w300' => 'https://image.tmdb.org/t/p/w300' . $r['poster_path'],
                    'overview' => $r['overview'] ?? '',
                    'rating' => round((float)($r['vote_average'] ?? 0), 1),
                ];
            }
        }
    }

    echo json_encode($results);
    exit;
}

// ── Set poster for a folder ──
if (isset($_GET['tmdb_set']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $folder = $input['folder'] ?? '';
    $posterUrl = $input['poster_url'] ?? '';
    $tmdbId = (int)($input['tmdb_id'] ?? 0);
    $title = $input['title'] ?? '';
    $overview = $input['overview'] ?? '';
    $year = $input['year'] ?? null;
    $rating = isset($input['rating']) && $input['rating'] > 0 ? round((float)$input['rating'], 1) : null;

    if (!$folder) { http_response_code(400); echo json_encode(['error' => 'missing folder']); exit; }

    $safeName   = basename($folder);
    $dbPath     = $resolvedPath . '/' . $safeName;
    $realPath   = realpath($dbPath);
    if (!$realPath || !is_path_within($realPath, $resolvedPath)) { http_response_code(403); echo json_encode(['error' => 'path not allowed']); exit; }
    if (!is_dir($dbPath) && !is_file($dbPath)) { http_response_code(404); echo json_encode(['error' => 'not found']); exit; }
    $fullPath = $realPath; // realpath pour cohérence avec les lookups (résout les symlinks NVMe)

    try {
        if (!$posterUrl) {
            // Reset poster to NULL for re-fetch, keep folder_type
            poster_log('SET reset | ' . $folder . ' → clearing poster for re-fetch');
            $db->prepare("INSERT INTO folder_posters (path) VALUES (:p) ON CONFLICT(path) DO UPDATE SET poster_url = NULL, tmdb_id = NULL, title = NULL, overview = NULL, verified = 0, match_attempts = 0, updated_at = datetime('now')")
               ->execute([':p' => $fullPath]);
        } else {
            // Check if tmdb_id changed — invalidate season children if so
            $oldStmt = $db->prepare("SELECT tmdb_id FROM folder_posters WHERE path = :p");
            $oldStmt->execute([':p' => $fullPath]);
            $oldTmdbId = (int)($oldStmt->fetchColumn() ?: 0);

            poster_log('SET poster | ' . $folder . ' → ' . ($title ?: '?') . ' (id=' . $tmdbId . ') ' . ($posterUrl === '__none__' ? '__none__' : 'poster') . ' verified=100');
            $db->prepare("INSERT INTO folder_posters (path, poster_url, tmdb_id, title, overview, tmdb_year, tmdb_rating, verified) VALUES (:p, :u, :i, :t, :o, :y, :r, 100)
              ON CONFLICT(path) DO UPDATE SET poster_url = :u, tmdb_id = :i, title = :t, overview = :o, tmdb_year = :y, tmdb_rating = :r, verified = 100, updated_at = datetime('now')")
               ->execute([':p' => $fullPath, ':u' => $posterUrl, ':i' => $tmdbId, ':t' => $title, ':o' => $overview, ':y' => $year, ':r' => $rating]);

            // If tmdb_id changed and this is a directory, reset season children inherited from old parent
            if ($tmdbId > 0 && $oldTmdbId > 0 && $tmdbId !== $oldTmdbId && is_dir($fullPath)) {
                $resetSeason = $db->prepare("UPDATE folder_posters SET poster_url = NULL, tmdb_id = NULL, verified = 0, match_attempts = 0, updated_at = datetime('now') WHERE path LIKE :prefix AND tmdb_id = :old_id AND verified < 100");
                $resetSeason->execute([':prefix' => $fullPath . '/%', ':old_id' => $oldTmdbId]);
                $resetCount = $resetSeason->rowCount();
                if ($resetCount > 0) poster_log('SET cascade | reset ' . $resetCount . ' season children (old_id=' . $oldTmdbId . ' new_id=' . $tmdbId . ')');
            }
        }
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        poster_log('SET error | ' . $folder . ' → ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'db error']);
    }
    exit;
}

// ── Set folder type (series/movies) ──
if (isset($_GET['folder_type_set']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $folder = $input['folder'] ?? '';
    $type = $input['folder_type'] ?? 'series';

    if (!$folder) { http_response_code(400); echo json_encode(['error' => 'missing folder']); exit; }
    if (!in_array($type, ['series', 'movies'], true)) { http_response_code(400); echo json_encode(['error' => 'invalid type']); exit; }

    $safeName2 = basename($folder);
    $dbPath2   = $resolvedPath . '/' . $safeName2;
    $realPath2 = realpath($dbPath2);
    if (!$realPath2 || !is_path_within($realPath2, $resolvedPath)) { http_response_code(403); echo json_encode(['error' => 'path not allowed']); exit; }
    if (!is_dir($dbPath2)) { http_response_code(404); echo json_encode(['error' => 'folder not found']); exit; }
    $fullPath = $realPath2; // use realpath to match what download.php resolves when navigating in

    try {
        poster_log('TYPE set | ' . $folder . ' → ' . $type);
        $db->prepare("INSERT INTO folder_posters (path, folder_type) VALUES (:p, :t)
                      ON CONFLICT(path) DO UPDATE SET folder_type = :t, updated_at = datetime('now')")
           ->execute([':p' => $fullPath, ':t' => $type]);
        // Reset children posters pour re-matching, mais préserver :
        //  - poster_url='__none__' verified=100 (user-hidden définitif)
        //  - verified >= 70 (auto-verified bulk OU human verified=100) — corrections manuelles préservées
        // Avant : seul verified=100 + __none__ était préservé → on perdait les fixes verified=70-99
        $resetStmt = $db->prepare("UPDATE folder_posters SET poster_url = NULL, tmdb_id = NULL, title = NULL, overview = NULL, verified = 0, match_attempts = 0, updated_at = datetime('now') WHERE path LIKE :prefix AND NOT (poster_url = '__none__' AND verified = 100) AND (verified IS NULL OR verified < 70)");
        $resetStmt->execute([':prefix' => $fullPath . '/%']);
        $resetCount = $resetStmt->rowCount();
        if ($resetCount > 0) poster_log('TYPE cascade | reset ' . $resetCount . ' children');
        echo json_encode(['success' => true, 'folder_type' => $type, 'reset' => $resetCount]);
    } catch (PDOException $e) {
        poster_log('DB error TYPE set | ' . $folder . ' → ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'db error']);
    }
    exit;
}

// ── Request AI recheck for a file/folder poster ──
if (isset($_GET['ai_recheck']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $name = $input['name'] ?? '';

    if (!$name) { http_response_code(400); echo json_encode(['error' => 'missing name']); exit; }

    $fullPath = realpath($resolvedPath . '/' . $name);
    if (!$fullPath || !is_path_within($fullPath, $resolvedPath)) { http_response_code(403); echo json_encode(['error' => 'path not allowed']); exit; }
    if (!is_dir($fullPath) && !is_file($fullPath)) { http_response_code(404); echo json_encode(['error' => 'not found']); exit; }

    try {
        // Mark as pending AI (verified=-1) so cron re-processes it
        // INSERT si pas d'entrée, UPDATE si existante
        // __none__ + verified=100 = choix humain définitif → jamais toucher
        // __none__ + verified<100 = skip automatique (skill) → réinitialisable
        poster_log('AI recheck | ' . $name . ' → mark for IA verification (ia_checked=0, verified=0)');
        $db->prepare("INSERT INTO folder_posters (path, ia_checked, verified) VALUES (:p, 0, 0)
                      ON CONFLICT(path) DO UPDATE SET ia_checked = 0, verified = CASE WHEN poster_url = '__none__' AND verified = 100 THEN verified ELSE 0 END")
           ->execute([':p' => $fullPath]);
        poster_log('AI recheck queued — will be verified on next IA scan run');
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        poster_log('DB error AI recheck | ' . $name . ' → ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'db error']);
    }
    exit;
}

// ── Reload all posters in current directory ──
if (isset($_GET['tmdb_reload']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // Reset children only — keep parent entry intact so propagation still works
        $stmt = $db->prepare("UPDATE folder_posters SET poster_url = NULL, tmdb_id = NULL, title = NULL, overview = NULL, verified = 0, match_attempts = 0, updated_at = datetime('now') WHERE path LIKE :prefix AND NOT (poster_url = '__none__' AND verified = 100)");
        $stmt->execute([':prefix' => $resolvedPath . '/%']);
        $reset = $stmt->rowCount();
        poster_log('RELOAD all | ' . basename($resolvedPath) . ' | reset=' . $reset . ' children (parent kept)');
        // Launch worker in background to rematch
        $script = realpath(__DIR__ . '/../tools/tmdb-worker.php');
        $logFile = dirname(DB_PATH) . '/tmdb-worker.log';
        // find_php_cli() pour portabilité Alpine/Debian (cf. ligne 285)
        shell_exec(sprintf('nohup %s %s --cron >> %s 2>&1 </dev/null &', escapeshellarg(find_php_cli()), escapeshellarg($script), escapeshellarg($logFile)));
        echo json_encode(['success' => true, 'reset' => $reset]);
    } catch (PDOException $e) {
        poster_log('RELOAD error | ' . basename($resolvedPath) . ' → ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'db error']);
    }
    exit;
}

/**
 * Search Wikimedia Commons for studio logos
 * Returns array of results formatted like TMDB results
 */
function search_wikimedia_logos(string $studioName, $ctx): array {
    $results = [];

    // Search for logo files on Wikimedia Commons
    $searchQuery = urlencode($studioName . ' logo');
    $searchUrl = "https://commons.wikimedia.org/w/api.php?action=query&list=search&srsearch={$searchQuery}&srnamespace=6&format=json&srlimit=3";

    $searchResp = @file_get_contents($searchUrl, false, $ctx);
    $searchData = $searchResp ? json_decode($searchResp, true) : null;

    if (!$searchData || empty($searchData['query']['search'])) {
        return [];
    }

    // Get image URLs for each result
    foreach ($searchData['query']['search'] as $item) {
        $title = $item['title'] ?? '';
        if (!$title) continue;

        // Get image info
        $infoUrl = "https://commons.wikimedia.org/w/api.php?action=query&titles=" . urlencode($title) . "&prop=imageinfo&iiprop=url|size&format=json";
        $infoResp = @file_get_contents($infoUrl, false, $ctx);
        $infoData = $infoResp ? json_decode($infoResp, true) : null;

        if (!$infoData || empty($infoData['query']['pages'])) continue;

        $page = reset($infoData['query']['pages']);
        if (empty($page['imageinfo'][0]['url'])) continue;

        $imageUrl = $page['imageinfo'][0]['url'];
        $width = $page['imageinfo'][0]['width'] ?? 0;
        $height = $page['imageinfo'][0]['height'] ?? 0;

        // Skip very small images (likely icons)
        if ($width < 200 || $height < 100) continue;

        // Skip very wide images (landscape logos don't work well in grid)
        if ($width > 0 && $height > 0 && ($width / $height) > 3) continue;

        // Clean title for display
        $displayTitle = str_replace(['File:', '.svg', '.png', '.jpg'], '', $title);
        $displayTitle = str_replace('_', ' ', $displayTitle);

        $results[] = [
            'id' => 0, // No TMDB ID for Wikimedia
            'title' => $displayTitle . ' (Wikimedia)',
            'year' => '',
            'type' => 'wikimedia',
            'poster' => $imageUrl,
            'poster_w300' => $imageUrl, // Wikimedia serves original size, browser will scale
            'overview' => 'Logo depuis Wikimedia Commons',
            'rating' => 0,
        ];

        if (count($results) >= 3) break; // Max 3 Wikimedia results
    }

    return $results;
}

// ── Web image search (DuckDuckGo) ──
if (isset($_GET['web_search'])) {
    $query = trim($_GET['web_search']);
    if (!$query) { echo '[]'; exit; }
    poster_log('WEB_SEARCH | query="' . $query . '"');
    echo json_encode(search_web_images($query));
    exit;
}

// ── Download web image, crop to 2:3 poster ratio, save locally ──
if (isset($_GET['web_poster_save']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!function_exists('imagecreatefromstring')) {
        http_response_code(500);
        echo json_encode(['error' => 'the PHP gd extension is missing']);
        exit;
    }
    $input = json_decode(file_get_contents('php://input'), true);
    $imageUrl = $input['image_url'] ?? '';
    if (!$imageUrl || !filter_var($imageUrl, FILTER_VALIDATE_URL)) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid url']);
        exit;
    }

    // Download image via curl
    $ch = curl_init();
    // Block SSRF: only allow http/https (no file://, gopher://, etc.)
    if (!preg_match('#^https?://#i', $imageUrl)) {
        http_response_code(400);
        echo json_encode(['error' => 'only http/https URLs allowed']);
        exit;
    }
    curl_setopt_array($ch, [
        CURLOPT_URL => $imageUrl,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_MAXFILESIZE => 10 * 1024 * 1024,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; ShareBox/1.0)',
        CURLOPT_HTTPHEADER => ['Accept: image/*'],
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $imageData = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!$imageData || $httpCode !== 200) {
        poster_log('WEB_SAVE error | download failed (' . $httpCode . ') ' . $imageUrl);
        http_response_code(502);
        echo json_encode(['error' => 'download failed']);
        exit;
    }

    // Create GD image
    $src = @imagecreatefromstring($imageData);
    if (!$src) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid image']);
        exit;
    }

    $srcW = imagesx($src);
    $srcH = imagesy($src);

    // Target: 300x450 (2:3 ratio)
    $dstW = 300;
    $dstH = 450;
    $targetRatio = $dstW / $dstH; // 0.667

    $srcRatio = $srcW / $srcH;

    if (abs($srcRatio - $targetRatio) < 0.08) {
        // Already close to 2:3 — just resize
        $cropX = 0; $cropY = 0; $cropW = $srcW; $cropH = $srcH;
    } elseif ($srcRatio > $targetRatio) {
        // Wider than 2:3 — crop sides (center)
        $cropH = $srcH;
        $cropW = (int)($srcH * $targetRatio);
        $cropX = (int)(($srcW - $cropW) / 2);
        $cropY = 0;
    } else {
        // Taller than 2:3 — crop bottom (bias top: title/face usually at top)
        $cropW = $srcW;
        $cropH = (int)($srcW / $targetRatio);
        $cropX = 0;
        $cropY = (int)(($srcH - $cropH) / 4);
    }

    $dst = imagecreatetruecolor($dstW, $dstH);
    imagecopyresampled($dst, $src, 0, 0, $cropX, $cropY, $dstW, $dstH, $cropW, $cropH);
    imagedestroy($src);

    $posterDir = poster_dir();
    $hash = substr(md5($imageUrl . microtime(true)), 0, 12);
    $filename = $hash . '.jpg';
    $filepath = $posterDir . '/' . $filename;

    // imagejpeg() to a path answers true on a write cut short (full disk): encode in memory
    // and check that every byte reached the file.
    ob_start();
    $encoded = @imagejpeg($dst, null, 92);
    $jpeg = (string)ob_get_clean();
    imagedestroy($dst);
    $saved = $encoded && $jpeg !== ''
        && (is_dir($posterDir) || @mkdir($posterDir, 0755, true))
        && @file_put_contents($filepath, $jpeg) === strlen($jpeg);
    if (!$saved) {
        @unlink($filepath);
        poster_log('WEB_SAVE error | cannot write ' . $filepath);
        http_response_code(500);
        echo json_encode(['error' => 'cannot save poster']);
        exit;
    }

    // Build URL accessible from browser
    $posterUrl = '/share/poster.php?f=' . $filename;

    poster_log('WEB_SAVE | ' . $imageUrl . ' → ' . $filename . ' (crop ' . $cropW . 'x' . $cropH . ' → ' . $dstW . 'x' . $dstH . ')');

    echo json_encode(['success' => true, 'poster_url' => $posterUrl]);
    exit;
}

/**
 * Search web images via DuckDuckGo (no API key required)
 */
function search_web_images(string $query): array {
    $ua = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    // Step 1: Get vqd token from DuckDuckGo
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://duckduckgo.com/?q=' . urlencode($query) . '&iar=images&iax=images&ia=images',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_USERAGENT => $ua,
        CURLOPT_HTTPHEADER => [
            'Accept: text/html,application/xhtml+xml',
            'Accept-Language: fr-FR,fr;q=0.9,en;q=0.8',
        ],
    ]);
    $html = curl_exec($ch);

    if (!$html) {
        poster_log('WEB_SEARCH error | DDG request failed: ' . curl_error($ch));
        curl_close($ch);
        return [];
    }

    // Extract vqd token (multiple regex patterns for robustness)
    $vqd = null;
    if (preg_match('/vqd=(["\'])([\d-]+)\1/', $html, $m)) {
        $vqd = $m[2];
    } elseif (preg_match('/vqd=([\d-]+)/', $html, $m)) {
        $vqd = $m[1];
    } elseif (preg_match('/vqd%3D([\d-]+)/', $html, $m)) {
        $vqd = $m[1];
    }

    if (!$vqd) {
        poster_log('WEB_SEARCH error | no vqd token found');
        curl_close($ch);
        return [];
    }

    // Step 2: Fetch image results
    $params = http_build_query([
        'l' => 'fr-fr',
        'o' => 'json',
        'q' => $query,
        'vqd' => $vqd,
        'f' => ',,,',
        'p' => '1',
    ]);
    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://duckduckgo.com/i.js?' . $params,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Referer: https://duckduckgo.com/',
            'Accept-Language: fr-FR,fr;q=0.9',
        ],
    ]);
    $json = curl_exec($ch);
    curl_close($ch);

    $data = $json ? json_decode($json, true) : null;
    if (!$data || empty($data['results'])) {
        poster_log('WEB_SEARCH error | no image results for "' . $query . '"');
        return [];
    }

    $results = [];
    foreach ($data['results'] as $r) {
        $w = (int)($r['width'] ?? 0);
        $h = (int)($r['height'] ?? 0);
        if ($w < 150 || $h < 150) continue;

        $ratio = $h > 0 ? $w / $h : 1;
        $isPortrait = ($ratio >= 0.45 && $ratio <= 0.85);

        $results[] = [
            'id' => 0,
            'title' => strip_tags($r['title'] ?? 'Image'),
            'year' => '',
            'type' => 'web',
            'poster' => $r['thumbnail'] ?? $r['image'],
            'poster_w300' => $r['image'],
            'overview' => ($r['source'] ?? '') . ($w ? " ({$w}x{$h})" : ''),
            'rating' => 0,
            'width' => $w,
            'height' => $h,
            'portrait' => $isPortrait,
        ];

        if (count($results) >= 50) break;
    }

    // Sort: portrait images first (ratio 0.45-0.85), then by closeness to 2:3
    usort($results, function ($a, $b) {
        // Portrait first
        if ($a['portrait'] !== $b['portrait']) return $b['portrait'] <=> $a['portrait'];
        // Then by closeness to 2:3 ratio
        $target = 2 / 3;
        $rA = $a['height'] > 0 ? $a['width'] / $a['height'] : 1;
        $rB = $b['height'] > 0 ? $b['width'] / $b['height'] : 1;
        return abs($rA - $target) <=> abs($rB - $target);
    });

    return array_values($results);
}

echo json_encode(['error' => 'unknown tmdb action']);
exit;
