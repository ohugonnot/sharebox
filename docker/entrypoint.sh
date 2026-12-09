#!/bin/sh
set -e

# ── Defaults ──────────────────────────────────────────────────────────────────
MEDIA_DIR="${SHAREBOX_MEDIA_DIR:-/media/}"
# Private mode appends the user name to BASE_PATH, so it must end with one slash
MEDIA_DIR="$(printf '%s' "$MEDIA_DIR" | sed 's:/*$::')/"
ADMIN_USER="${SHAREBOX_ADMIN_USER:-admin}"
ADMIN_PASS="${SHAREBOX_ADMIN_PASS:-}"
MAX_CONCURRENT="${SHAREBOX_STREAM_MAX_CONCURRENT:-4}"
REMUX_ENABLED="${SHAREBOX_STREAM_REMUX_ENABLED:-false}"
REMUX_MODE="${SHAREBOX_STREAM_REMUX_MODE:-}"
QUOTA_TB="${SHAREBOX_BANDWIDTH_QUOTA_TB:-100}"

# ── Validate numeric/boolean env ─────────────────────────────────────────────
# These three are interpolated RAW (unquoted) into define() below, so a value
# like "1);system($_GET[x]);//" would become executable PHP. Enforce strict
# types and fall back to safe defaults otherwise.
case "$MAX_CONCURRENT" in ''|*[!0-9]*) echo "ShareBox: invalid SHAREBOX_STREAM_MAX_CONCURRENT='$MAX_CONCURRENT', using 4"; MAX_CONCURRENT=4 ;; esac
case "$QUOTA_TB" in ''|*[!0-9]*) echo "ShareBox: invalid SHAREBOX_BANDWIDTH_QUOTA_TB='$QUOTA_TB', using 100"; QUOTA_TB=100 ;; esac
case "$REMUX_ENABLED" in true|false) ;; *) echo "ShareBox: invalid SHAREBOX_STREAM_REMUX_ENABLED='$REMUX_ENABLED', using false"; REMUX_ENABLED=false ;; esac
case "$REMUX_MODE" in ''|off|optin|on) ;; *) echo "ShareBox: invalid SHAREBOX_STREAM_REMUX_MODE='$REMUX_MODE', ignoring"; REMUX_MODE= ;; esac

# ── Generate config.php ──────────────────────────────────────────────────────
# Sanitize strings to prevent PHP injection via single-quotes in env vars
sanitize() { printf '%s' "$1" | sed "s/'/\\\\'/g"; }

cat > /app/config.php <<PHPEOF
<?php
define('BASE_PATH', '$(sanitize "$MEDIA_DIR")');
define('DB_PATH', '/data/share.db');
define('XACCEL_PREFIX', '/internal-download');
define('DL_BASE_URL', '/dl/');
define('STREAM_MAX_CONCURRENT', ${MAX_CONCURRENT});
define('STREAM_REMUX_ENABLED', ${REMUX_ENABLED});
${REMUX_MODE:+define('STREAM_REMUX_MODE', '${REMUX_MODE}');}
define('STREAM_LOG', '/data/stream.log');
define('PROBE_SLOT_DIR', '/data');
define('UHD_LOCK_PATH', '/data/stream_uhd.lock');
define('BANDWIDTH_QUOTA_TB', ${QUOTA_TB});
PHPEOF

# ── Optional: TMDB API key for poster grid ──────────────────────────────────
if [ -n "${SHAREBOX_TMDB_API_KEY:-}" ]; then
    echo "define('TMDB_API_KEY', '$(sanitize "$SHAREBOX_TMDB_API_KEY")');" >> /app/config.php
fi

# ── Optional PUID/PGID: match the host owner of bind-mounted /data ──────────
if [ -n "${PGID:-}" ]; then
    case "$PGID" in
        0|*[!0-9]*) echo "ShareBox: invalid PGID='$PGID', ignored" ;;
        *) groupmod -o -g "$PGID" www-data ;;
    esac
fi
if [ -n "${PUID:-}" ]; then
    case "$PUID" in
        0|*[!0-9]*) echo "ShareBox: invalid PUID='$PUID', ignored" ;;
        *) usermod -o -u "$PUID" www-data ;;
    esac
fi

# ── Permissions ──────────────────────────────────────────────────────────────
mkdir -p /data /run/nginx
chown www-data:www-data /data

# ── Restore DB from backup if missing (e.g. first start after volume wipe) ──
if [ ! -f /data/share.db ] && [ -f /data/share.db.bak ]; then
    cp /data/share.db.bak /data/share.db
    echo "ShareBox DB: restored from backup"
fi

# ── Create admin user in DB (PHP session auth) ──────────────────────────────
# Must run before the DB exists: first start is detected from its absence.
FIRST_RUN=0
[ -f /data/share.db ] || FIRST_RUN=1
if [ -n "$ADMIN_PASS" ]; then
    WEAK_PASS=0
    case "$(printf '%s' "$ADMIN_PASS" | tr 'A-Z' 'a-z')" in changeme|sharebox|admin|password) WEAK_PASS=1 ;; esac
    [ "${#ADMIN_PASS}" -lt 8 ] && WEAK_PASS=1
    if [ "$WEAK_PASS" = "1" ]; then
        if [ "$FIRST_RUN" = "1" ]; then
            echo "ShareBox: SHAREBOX_ADMIN_PASS is too weak (min. 8 characters, not changeme/sharebox/admin/password)." >&2
            echo "ShareBox: pick a stronger password, or unset the variable to get a random one in these logs." >&2
            exit 1
        fi
        echo "ShareBox: WARNING - SHAREBOX_ADMIN_PASS is weak; change the admin password in the web UI."
    fi
fi
export SHAREBOX_ADMIN_USER="$ADMIN_USER"
export SHAREBOX_ADMIN_PASS="$ADMIN_PASS"
# error_log=/dev/null: auth.php logs a pointer to its own password file; the banner below is enough.
GENERATED_PASS=$(php -d display_errors=stderr -d error_log=/dev/null -r '
    require "/app/db.php";
    require "/app/auth.php";
    $p = ensure_admin_exists();
    if ($p !== null) echo $p;
')
if [ -n "$GENERATED_PASS" ]; then
    # The log line is lost when the container is recreated; keep a root-only copy.
    (umask 077; printf '%s\n' "$GENERATED_PASS" > /data/initial-admin-password)
    echo "=============================================================="
    echo " ShareBox - first start"
    echo "   URL           : http://<host>:<port>/share/"
    echo "   User          : $ADMIN_USER"
    echo "   Password      : $GENERATED_PASS"
    echo "   (also saved in /data/initial-admin-password)"
    echo " Nothing is shared yet: create a link in /share."
    echo "=============================================================="
fi
chown www-data:www-data /data/share.db 2>/dev/null || true

# ── Retire the saved first-start password once it opens no account any more ──
# Exit 3 = verified against every user, none matches (any other failure keeps the file).
if [ -f /data/initial-admin-password ]; then
    saved_pass_rc=0
    php -r '
        require "/app/db.php";
        $saved = rtrim((string) file_get_contents("/data/initial-admin-password"), "\r\n");
        foreach (get_db()->query("SELECT password_hash FROM users")->fetchAll(PDO::FETCH_COLUMN) as $hash) {
            if (password_verify($saved, $hash)) exit(0);
        }
        exit(3);
    ' 2>/dev/null || saved_pass_rc=$?
    if [ "$saved_pass_rc" = 3 ]; then
        rm -f /data/initial-admin-password
        echo "ShareBox: removed /data/initial-admin-password (the admin password was changed)."
    fi
fi

# Si le dossier média a un GID différent, ajouter www-data à ce groupe
# Permet de lire les fichiers montés depuis le host (ex: /home/user/media:ro)
MEDIA_GID=$(stat -c '%g' "$MEDIA_DIR" 2>/dev/null || echo "")
if [ -n "$MEDIA_GID" ] && [ "$MEDIA_GID" != "0" ] && [ "$MEDIA_GID" != "82" ]; then
    # The gid may already exist in the image (100 users, 101 nginx): join that group.
    MEDIA_GROUP=$(getent group "$MEDIA_GID" | cut -d: -f1)
    if [ -z "$MEDIA_GROUP" ]; then
        MEDIA_GROUP=mediagroup
        addgroup -g "$MEDIA_GID" "$MEDIA_GROUP" \
            || echo "ShareBox: cannot create a group with id $MEDIA_GID, $MEDIA_DIR may be unreadable"
    fi
    addgroup www-data "$MEDIA_GROUP" \
        || echo "ShareBox: cannot add www-data to group $MEDIA_GROUP, $MEDIA_DIR may be unreadable"
fi

# ── Demo data (optional) ────────────────────────────────────────────────────
# Crée uniquement les médias d'exemple. Le matching des affiches est délégué au VRAI
# worker (lancé en tâche de fond après le démarrage des services) : la démo emprunte
# ainsi le même chemin de code qu'une install réelle, au lieu d'un seed en dur.
if [ "${SHAREBOX_DEMO_DATA:-}" = "true" ]; then
    /bin/sh /docker/demo-data.sh "$MEDIA_DIR"
fi

# ── Stale demo link: an install created with the old DEMO_DATA=true default ──
# would otherwise keep its real media public on /dl/browse.
if [ "${SHAREBOX_DEMO_DATA:-}" != "true" ]; then
    php -r '
        require "/app/db.php";
        $st = get_db()->prepare("DELETE FROM links WHERE token = ? AND name = ?");
        $st->execute(["browse", "ShareBox Demo"]);
        if ($st->rowCount() > 0) echo "ShareBox: removed the stale demo link /dl/browse (SHAREBOX_DEMO_DATA is not true).\n";
    ' 2>/dev/null || true
fi

# ── Auto-share : lien public vers /media, seulement pour les médias de démo ──
# Le marqueur est écrit par demo-data.sh : jamais de partage sur de vrais médias.
if [ "${SHAREBOX_DEMO_DATA:-}" = "true" ]; then
    if [ -f "${MEDIA_DIR%/}/.sharebox-demo" ]; then
        php -r '
            $mediaDir = $argv[1];
            require "/app/db.php";
            $db = get_db();
            // Upsert: create or fix the browse link
            $db->prepare("INSERT INTO links (token, path, type, name) VALUES (?, ?, ?, ?)
                          ON CONFLICT(token) DO UPDATE SET path = excluded.path")
               ->execute(["browse", $mediaDir, "directory", "ShareBox Demo"]);
            echo "Auto-share: /dl/browse -> $mediaDir\n";
        ' -- "$MEDIA_DIR" 2>/dev/null || true
        chown -R www-data:www-data /data
        chown root:root /data/initial-admin-password 2>/dev/null || true
    else
        echo "ShareBox: SHAREBOX_DEMO_DATA=true but $MEDIA_DIR holds real files (no demo marker): nothing is shared."
    fi
fi

# ── PHP limits (streaming + large uploads) ──────────────────────────────────
cat > /usr/local/etc/php/conf.d/sharebox.ini <<PHPINI
max_execution_time = 14400
max_input_time = 300
memory_limit = 512M
post_max_size = 100M
upload_max_filesize = 100M
display_errors = Off
log_errors = On
error_log = /proc/self/fd/2
PHPINI

# ── Cron (bandwidth history + hourly DB backup) ──────────────────────────────
{
    echo "* * * * * php /app/cron/record_netspeed.php"
    echo "0 * * * * php /app/cron/backup_db.php"
    # Stale HLS temp dirs (same rule as cron/sharebox.cron on bare metal)
    echo "*/15 * * * * find /data/hls_cache -mindepth 1 -maxdepth 1 -name \"hls_*\" -type d -mmin +120 -exec rm -rf {} + 2>/dev/null"
    # Worker affiches TMDB : découvre les nouveaux dossiers et matche via TMDB.
    # Absent par défaut de l'image jusqu'ici → un install Docker n'avait jamais de
    # cron poster (seul le ?posters au browse alimentait la grille).
    [ -n "${SHAREBOX_TMDB_API_KEY:-}" ] && echo "*/10 * * * * php /app/tools/tmdb-worker.php >> /data/tmdb-worker.log 2>&1"
} > /etc/crontabs/www-data
crond -b -l 8

# Initial DB backup at startup (cron only fires on the hour)
php /app/cron/backup_db.php 2>/dev/null || true

# Root-side PHP above (admin bootstrap + backup) may have created share.db-wal /
# -shm owned by root; php-fpm runs as www-data and must write them (WAL needs -shm
# writable even for reads). Re-own before starting services.
chown www-data:www-data /data/share.db /data/share.db-wal /data/share.db-shm /data/share.db.bak 2>/dev/null || true

# ── Trusted reverse proxies (optional) ───────────────────────────────────────
# Behind a proxy every visitor shows the proxy's address, so one client's failed
# logins lock everybody out. X-Forwarded-For is believed only from these peers.
REALIP_CONF=/etc/nginx/sharebox-realip.conf
: > "$REALIP_CONF"
set -f
for proxy in $(printf '%s' "${SHAREBOX_TRUSTED_PROXIES:-}" | tr ',' ' '); do
    case "$proxy" in
        *[!0-9a-fA-F:./]*) echo "ShareBox: invalid SHAREBOX_TRUSTED_PROXIES entry '$proxy', ignored"; continue ;;
        *[.:]*) echo "set_real_ip_from $proxy;" >> "$REALIP_CONF" ;;
        *) echo "ShareBox: invalid SHAREBOX_TRUSTED_PROXIES entry '$proxy', ignored" ;;
    esac
done
set +f
if [ -s "$REALIP_CONF" ]; then
    printf '%s\n' 'real_ip_header X-Forwarded-For;' 'real_ip_recursive on;' >> "$REALIP_CONF"
    if ! nginx -t >/dev/null 2>&1; then
        echo "ShareBox: SHAREBOX_TRUSTED_PROXIES rejected by nginx, ignored"
        : > "$REALIP_CONF"
    fi
fi

# ── Start services ───────────────────────────────────────────────────────────
php-fpm -D

# ── Bootstrap démo : peuple les affiches via le vrai worker ──────────────────
# En tâche de fond (www-data, propriétaire de la DB) pour ne pas bloquer le démarrage —
# les affiches apparaissent en ~1 min, exactement comme le premier passage de cron
# sur une install fraîche. Pas de seed en dur : même chemin de code que la prod.
if [ "${SHAREBOX_DEMO_DATA:-}" = "true" ] && [ -n "${SHAREBOX_TMDB_API_KEY:-}" ]; then
    # $MEDIA_DIR passé via une variable exportée (pas d'interpolation dans la chaîne -c) →
    # aucune injection shell possible même si l'env contient des guillemets/backticks.
    export _DEMO_MEDIA_DIR="$MEDIA_DIR"
    su -s /bin/sh www-data -c 'php /docker/demo-bootstrap.php "$_DEMO_MEDIA_DIR" >> /data/tmdb-worker.log 2>&1' &
fi

echo "ShareBox ready: http://<host>:<port>/share/ (the port you published, 8080 by default)"
exec nginx -g 'daemon off;'
