<?php
/**
 * Gestion de la base de données SQLite
 * La BDD est créée automatiquement au premier appel
 */

if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}

/**
 * Sauvegarde passive de la base vers share.db.bak.
 * Appelée par un cron dédié (cron/backup_db.php), JAMAIS depuis get_db() : une
 * requête web ne doit pas déclencher une copie complète de la base.
 * PASSIVE : ne bloque ni readers ni writers.
 */
function backup_db(): void {
    if (!defined('DB_PATH')) return;
    $dbFile = DB_PATH;
    if (!file_exists($dbFile)) return;
    $db = get_db();
    // Flush the WAL into the main db file FIRST — in WAL mode the main file can
    // stay tiny (data lives in -wal) until a checkpoint, so the size guard must
    // run after, not before. PASSIVE ne bloque ni readers ni writers.
    $db->exec('PRAGMA wal_checkpoint(PASSIVE)');
    clearstatcache(true, $dbFile);
    if (filesize($dbFile) <= 4096) return;  // base vide / non initialisée → skip
    @copy($dbFile, dirname($dbFile) . '/share.db.bak');
}

/**
 * Retourne une connexion PDO vers la base SQLite
 * Crée les tables si elles n'existent pas encore
 */
function get_db(): PDO {
    static $db = null;
    if ($db !== null) return $db;

    if (!defined('DB_PATH')) {
        throw new RuntimeException('DB_PATH not defined — config.php not loaded');
    }

    $dbFile = DB_PATH;
    $dbExisted = file_exists($dbFile) && filesize($dbFile) > 0;

    $db = new PDO('sqlite:' . $dbFile, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // WAL : lectures concurrentes sans bloquer les écritures
    $statements = [
        'PRAGMA journal_mode=WAL',
        'PRAGMA busy_timeout=10000',
    ];
    foreach ($statements as $s) $db->query($s);

    // Purge auto des liens expirés (max 1x/heure, via fichier sentinel)
    if ($dbExisted) {
        $purgeFlag = sys_get_temp_dir() . '/sharebox_purge_links';
        if (!file_exists($purgeFlag) || (time() - filemtime($purgeFlag)) > 3600) {
            $db->exec("DELETE FROM links WHERE expires_at IS NOT NULL AND expires_at != '' AND expires_at < datetime('now')");
            @touch($purgeFlag);
        }
    }

    // NB : la sauvegarde de la base n'est PAS faite ici. Un simple GET (y compris
    // les endpoints pollés du dashboard) ne doit pas déclencher un @copy() de toute
    // la base — coûteux sur carte SD de Pi. Voir backup_db() + cron/backup_db.php.

    // Crée les tables si elles n'existent pas
    $db->query("
        CREATE TABLE IF NOT EXISTS probe_cache (
            path TEXT NOT NULL PRIMARY KEY,
            mtime INTEGER NOT NULL,
            result TEXT NOT NULL
        )
    ");

    $db->query("
        CREATE TABLE IF NOT EXISTS subtitle_cache (
            path TEXT NOT NULL,
            track INTEGER NOT NULL,
            mtime INTEGER NOT NULL,
            vtt TEXT NOT NULL,
            PRIMARY KEY (path, track)
        )
    ");

    // Cache HTTP des recherches TMDB (et autres APIs externes idempotentes)
    // key = md5 de l'URL complète (avec query params), value = JSON brut
    // expires_at = timestamp Unix → cleanup auto à la lecture
    $db->query("
        CREATE TABLE IF NOT EXISTS tmdb_cache (
            cache_key   TEXT NOT NULL PRIMARY KEY,
            value       TEXT NOT NULL,
            expires_at  INTEGER NOT NULL
        )
    ");
    $db->query("CREATE INDEX IF NOT EXISTS idx_tmdb_cache_expires ON tmdb_cache(expires_at)");

    $db->query("
        CREATE TABLE IF NOT EXISTS links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            token TEXT NOT NULL UNIQUE,
            path TEXT NOT NULL,
            type TEXT NOT NULL DEFAULT 'file',
            name TEXT NOT NULL,
            password_hash TEXT DEFAULT NULL,
            expires_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            download_count INTEGER NOT NULL DEFAULT 0
        )
    ");

    $db->query("
        CREATE TABLE IF NOT EXISTS net_speed (
            ts INTEGER NOT NULL,
            upload REAL NOT NULL,
            download REAL NOT NULL
        )
    ");
    $db->query("CREATE INDEX IF NOT EXISTS idx_net_speed_ts ON net_speed(ts)");
    $db->query("CREATE INDEX IF NOT EXISTS idx_links_expires ON links(expires_at)");
    $db->query("CREATE INDEX IF NOT EXISTS idx_links_created ON links(created_at DESC)");

    // ── Migrations one-shot via PRAGMA user_version ─────────────────────────
    $version = (int)$db->query('PRAGMA user_version')->fetchColumn();
    $targetVersion = 22; // bump when adding migrations
    if ($version >= $targetVersion) return $db;

    if ($version < 1) {
        // v1 : supprimer password_plain si elle existe (ancienne colonne insecure)
        $cols = array_column($db->query("PRAGMA table_info(links)")->fetchAll(), 'name');
        if (in_array('password_plain', $cols, true)) {
            // SQLite < 3.35 ne supporte pas DROP COLUMN — on vide la colonne
            $db->prepare("UPDATE links SET password_plain = NULL WHERE password_plain IS NOT NULL")->execute();
        }
        $db->query('PRAGMA user_version = 1');
    }

    if ($version < 2) {
        // v2 : table pour les posters TMDB (cache par chemin de dossier)
        $db->query("
            CREATE TABLE IF NOT EXISTS folder_posters (
                path TEXT NOT NULL PRIMARY KEY,
                poster_url TEXT,
                tmdb_id INTEGER,
                title TEXT,
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ");
        $db->query('PRAGMA user_version = 2');
    }

    if ($version < 3) {
        // v3 : ajouter overview (résumé TMDB) à folder_posters
        $cols = array_column($db->query("PRAGMA table_info(folder_posters)")->fetchAll(), 'name');
        if (!in_array('overview', $cols, true)) {
            $db->query("ALTER TABLE folder_posters ADD COLUMN overview TEXT");
        }
        $db->query('PRAGMA user_version = 3');
    }

    if ($version < 4) {
        // v4 : type de dossier (series ou movies) pour adapter le rendu grille
        $cols = array_column($db->query("PRAGMA table_info(folder_posters)")->fetchAll(), 'name');
        if (!in_array('folder_type', $cols, true)) {
            $db->query("ALTER TABLE folder_posters ADD COLUMN folder_type TEXT DEFAULT 'series'");
        }
        $db->query('PRAGMA user_version = 4');
    }

    if ($version < 5) {
        // v5 : flag verified pour éviter de re-vérifier les matchs AI confirmés
        $cols = array_column($db->query("PRAGMA table_info(folder_posters)")->fetchAll(), 'name');
        if (!in_array('verified', $cols, true)) {
            $db->query("ALTER TABLE folder_posters ADD COLUMN verified INTEGER DEFAULT 0");
        }
        $db->query('PRAGMA user_version = 5');
    }

    if ($version < 6) {
        // v6 : compteur de tentatives AI (abandon après N échecs)
        $cols = array_column($db->query("PRAGMA table_info(folder_posters)")->fetchAll(), 'name');
        if (!in_array('ai_attempts', $cols, true)) {
            $db->query("ALTER TABLE folder_posters ADD COLUMN ai_attempts INTEGER DEFAULT 0");
        }
        $db->query('PRAGMA user_version = 6');
    }

    if ($version < 7) {
        // v7 : année et type TMDB pour enrichir le contexte AI de vérification
        $cols = array_column($db->query("PRAGMA table_info(folder_posters)")->fetchAll(), 'name');
        if (!in_array('tmdb_year', $cols, true)) {
            $db->query("ALTER TABLE folder_posters ADD COLUMN tmdb_year TEXT");
        }
        if (!in_array('tmdb_type', $cols, true)) {
            $db->query("ALTER TABLE folder_posters ADD COLUMN tmdb_type TEXT");
        }
        $db->query('PRAGMA user_version = 7');
    }

    if ($version < 8) {
        // v8 : table users pour l'authentification PHP
        $db->query("
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT 'admin',
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ");
        $db->query('PRAGMA user_version = 8');
    }

    if ($version < 9) {
        // v9 : mode privé par utilisateur
        $cols = array_column($db->query("PRAGMA table_info(users)")->fetchAll(), 'name');
        if (!in_array('private', $cols, true)) {
            $db->query("ALTER TABLE users ADD COLUMN private INTEGER NOT NULL DEFAULT 0");
        }
        $db->query('PRAGMA user_version = 9');
    }

    if ($version < 10) {
        // v10 : attribution des liens à leur créateur
        $cols = array_column($db->query("PRAGMA table_info(links)")->fetchAll(), 'name');
        if (!in_array('created_by', $cols, true)) {
            $db->query("ALTER TABLE links ADD COLUMN created_by TEXT"); // soft ref to users.username
        }
        $db->query('PRAGMA user_version = 10');
    }

    if ($version < 11) {
        // v11 : rename ai_attempts → match_attempts (nom plus précis, pas lié à l'IA)
        $cols = array_column($db->query('PRAGMA table_info(folder_posters)')->fetchAll(), 'name');
        if (in_array('ai_attempts', $cols, true) && !in_array('match_attempts', $cols, true)) {
            $db->query('ALTER TABLE folder_posters RENAME COLUMN ai_attempts TO match_attempts');
        }
        $db->query('PRAGMA user_version = 11');
    }

    if ($version < 12) {
        // v12 : limite optionnelle de téléchargements par lien
        $cols = array_column($db->query("PRAGMA table_info(links)")->fetchAll(), 'name');
        if (!in_array('max_downloads', $cols, true)) {
            $db->query("ALTER TABLE links ADD COLUMN max_downloads INTEGER DEFAULT NULL");
        }
        $db->query('PRAGMA user_version = 12');
    }

    if ($version < 13) {
        // v13 : logs de téléchargement (30 jours de rétention)
        $db->query("
            CREATE TABLE IF NOT EXISTS download_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                link_id INTEGER NOT NULL,
                ip TEXT NOT NULL,
                downloaded_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ");
        $db->query("CREATE INDEX IF NOT EXISTS idx_dl_logs_link ON download_logs(link_id)");
        $db->query("CREATE INDEX IF NOT EXISTS idx_dl_logs_ts ON download_logs(downloaded_at DESC)");
        $db->query('PRAGMA user_version = 13');
    }

    if ($version < 14) {
        // v14 : logs d'activité système (connexions, liens, actions admin)
        $db->query("
            CREATE TABLE IF NOT EXISTS activity_logs (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                event_type  TEXT NOT NULL,
                username    TEXT,
                ip          TEXT,
                details     TEXT,
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ");
        $db->query("CREATE INDEX IF NOT EXISTS idx_activity_ts ON activity_logs(created_at DESC)");
        $db->query('PRAGMA user_version = 14');
    }

    if ($version < 15) {
        // v15 : note TMDB (vote_average) pour badge sur les cartes grille
        $cols = array_column($db->query("PRAGMA table_info(folder_posters)")->fetchAll(), 'name');
        if (!in_array('tmdb_rating', $cols, true)) {
            $db->query("ALTER TABLE folder_posters ADD COLUMN tmdb_rating REAL");
        }
        $db->query('PRAGMA user_version = 15');
    }

    if ($version < 16) {
        // v16 : historique de visionnage par utilisateur
        $db->query("
            CREATE TABLE IF NOT EXISTS watch_history (
                user         TEXT NOT NULL,
                path         TEXT NOT NULL,
                watched_at   TEXT NOT NULL DEFAULT (datetime('now')),
                duration_sec INTEGER,
                PRIMARY KEY (user, path)
            )
        ");
        $db->query("CREATE INDEX IF NOT EXISTS idx_watch_user ON watch_history(user)");
        $db->query('PRAGMA user_version = 16');
    }

    if ($version < 17) {
        // v17 : historique réseau agrégé (hourly + daily) pour les vues 1m et 1an
        $db->query("
            CREATE TABLE IF NOT EXISTS net_speed_hourly (
                hour_ts  INTEGER PRIMARY KEY,
                upload   REAL NOT NULL,
                download REAL NOT NULL
            )
        ");
        $db->query("
            CREATE TABLE IF NOT EXISTS net_speed_daily (
                day_ts   INTEGER PRIMARY KEY,
                upload   REAL NOT NULL,
                download REAL NOT NULL
            )
        ");
        // Backfill depuis les données brutes existantes
        // Note: SQLite n'a pas 'start of hour' — on utilise l'arithmétique entière
        $db->query("
            INSERT OR IGNORE INTO net_speed_hourly (hour_ts, upload, download)
            SELECT (ts/3600)*3600, AVG(upload), AVG(download)
            FROM net_speed
            WHERE ts < (strftime('%s','now') / 3600) * 3600
            GROUP BY (ts/3600)*3600
        ");
        $db->query("
            INSERT OR IGNORE INTO net_speed_daily (day_ts, upload, download)
            SELECT (ts/86400)*86400, AVG(upload), AVG(download)
            FROM net_speed
            WHERE ts < strftime('%s','now','start of day')
            GROUP BY (ts/86400)*86400
        ");
        $db->query('PRAGMA user_version = 17');
    }

    if ($version < 18) {
        // v18 : colonne ia_checked pour le scan TMDB IA (0=pas scanné, 1=confirmé par IA)
        $cols = array_column($db->query("PRAGMA table_info(folder_posters)")->fetchAll(), 'name');
        if (!in_array('ia_checked', $cols, true)) {
            $db->exec("ALTER TABLE folder_posters ADD COLUMN ia_checked INTEGER DEFAULT 0");
        }
        $db->query('PRAGMA user_version = 18');
    }

    if ($version < 19) {
        // v19 : index composite pour accélérer la requête pending du worker
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fp_pending ON folder_posters(poster_url, match_attempts)");
        $db->query('PRAGMA user_version = 19');
    }

    if ($version < 20) {
        // v20 : fix DEFAULT 'admin' → DEFAULT 'user' on users.role (SQLite can't ALTER COLUMN)
        $db->exec("ALTER TABLE users RENAME TO users_v19");
        $db->exec("
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT 'user',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                private INTEGER NOT NULL DEFAULT 0
            )
        ");
        $db->exec("INSERT INTO users SELECT id, username, password_hash, role, created_at, private FROM users_v19");
        $db->exec("DROP TABLE users_v19");
        $db->query('PRAGMA user_version = 20');
    }

    if ($version < 21) {
        // v21 : hauteur vidéo mémorisée à part. On ne peut pas la ranger dans
        // probe_cache : une entrée partielle y serait servie telle quelle au
        // player, qui y perdrait ses pistes audio et ses sous-titres.
        $db->query("
            CREATE TABLE IF NOT EXISTS video_height_cache (
                path TEXT NOT NULL PRIMARY KEY,
                mtime INTEGER NOT NULL,
                height INTEGER NOT NULL
            )
        ");
        $db->query('PRAGMA user_version = 21');
    }

    /** @phpstan-ignore smaller.alwaysTrue */
    if ($version < 22) {
        // v22 : share-link password attempts, counted server-side per (token, ip)
        $db->query("
            CREATE TABLE IF NOT EXISTS share_attempts (
                token TEXT NOT NULL,
                ip TEXT NOT NULL,
                count INTEGER NOT NULL,
                first_ts INTEGER NOT NULL,
                PRIMARY KEY (token, ip)
            )
        ");
        $db->query('PRAGMA user_version = 22');
    }

    /** @phpstan-ignore smaller.alwaysTrue */
    if ($version < $targetVersion) {
        error_log('ShareBox DB migrated from v' . $version . ' to v' . $targetVersion);
    }

    return $db;
}

/**
 * Purge les entrées probe_cache orphelines (fichiers plus partagés).
 * Appelé périodiquement (cron ou admin), pas à chaque requête.
 */
function purge_probe_cache(PDO $db): int {
    $where = "NOT EXISTS (
        SELECT 1 FROM links
        WHERE probe_cache.path = links.path
           OR probe_cache.path LIKE rtrim(links.path, '/') || '/%'
    )";
    $stmt = $db->prepare("DELETE FROM probe_cache WHERE $where");
    $stmt->execute();
    $count = $stmt->rowCount();
    // Purge aussi le cache sous-titres orphelin
    $stmt2 = $db->prepare("DELETE FROM subtitle_cache WHERE NOT EXISTS (
        SELECT 1 FROM links
        WHERE subtitle_cache.path = links.path
           OR subtitle_cache.path LIKE rtrim(links.path, '/') || '/%'
    )");
    $stmt2->execute();
    return $count + $stmt2->rowCount();
}

// Next to the database, so it is writable and survives a container rebuild (the app dir is root-owned in Docker).
function poster_dir(): string {
    return dirname(DB_PATH) . '/posters';
}
