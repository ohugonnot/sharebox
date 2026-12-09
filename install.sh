#!/usr/bin/env bash
# ============================================================================
# ShareBox — Automated Installer
# Self-hosted file sharing with built-in video streaming
#
# Usage:
#   curl -fsSL https://raw.githubusercontent.com/ohugonnot/sharebox/master/install.sh | sudo bash
#   # or
#   wget -qO- https://raw.githubusercontent.com/ohugonnot/sharebox/master/install.sh | sudo bash
# ============================================================================

set -euo pipefail

# --- Colors ---
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
CYAN='\033[0;36m'
BOLD='\033[1m'
NC='\033[0m'

info()  { echo -e "${CYAN}[*]${NC} $*"; }
ok()    { echo -e "${GREEN}[+]${NC} $*"; }
warn()  { echo -e "${YELLOW}[!]${NC} $*"; }
err()   { echo -e "${RED}[x]${NC} $*"; exit 1; }

STATE_DIR="/var/lib/sharebox"

# Writes stdin to the site file $1. A file changed since the installer wrote it (its checksum
# is recorded) is kept: it may carry a server name or TLS lines added by hand or by certbot.
# The new text then waits in $SITE_CONF_PROPOSED, where no web server include picks it up.
SITE_CONF_KEPT=""
write_site_conf() {
    local id="${1#/etc/}"
    id="${id//\//-}"
    SITE_CONF_RECORD="$STATE_DIR/$id.sha256"
    SITE_CONF_PROPOSED="$STATE_DIR/proposed/$id"
    mkdir -p "$STATE_DIR/proposed"
    cat > "$SITE_CONF_PROPOSED"
    if [[ ! -e "$1" ]] || cmp -s "$1" "$SITE_CONF_PROPOSED" || sha256sum --status -c "$SITE_CONF_RECORD" 2>/dev/null; then
        cp "$SITE_CONF_PROPOSED" "$1"
        record_site_conf "$1"
    else
        SITE_CONF_KEPT=1
    fi
}

record_site_conf() {
    rm "$SITE_CONF_PROPOSED"
    sha256sum "$1" > "$SITE_CONF_RECORD"
}

# Says what became of a kept site file $1; the rest of the arguments is the config test.
# Older installers recorded no checksum and could leave a file that opens /share/ to
# everybody, or one the web server refuses: with such a file, the new one takes over when it
# passes the test.
settle_kept_site_conf() {
    local conf="$1" aside fault="" open=""
    shift
    [[ -n "$SITE_CONF_KEPT" ]] || return 0
    if [[ ! -e "$SITE_CONF_RECORD" ]]; then
        if apache_share_open "$conf"; then
            open=1
            fault="let anyone reach /share/ without a password"
        elif ! "$@" &>/dev/null; then
            fault="failed the configuration test"
        fi
    fi
    if [[ -n "$fault" ]]; then
        mkdir -p "$STATE_DIR/replaced"
        aside="$STATE_DIR/replaced/${SITE_CONF_PROPOSED##*/}.$(date +%Y%m%d-%H%M%S)"
        cp -p "$conf" "$aside"
        cp "$SITE_CONF_PROPOSED" "$conf"
        if "$@" &>/dev/null; then
            record_site_conf "$conf"
            SITE_CONF_KEPT=""
            warn "$conf came from an older installer and $fault: replaced by the new version. The old file is in $aside (merge back from it any HTTPS or custom lines you need)."
            return 0
        fi
        cp -p "$aside" "$conf"
        rm "$aside"
        if [[ -n "$open" ]]; then
            # Stop here: a success banner would hide that /share/ is open to everybody.
            stop_apache_setup "${BOLD}$conf lets anyone reach /share/ without a password${NC}, and the web server refuses the new version. Fix it by hand from $SITE_CONF_PROPOSED, then run the installer again."
        fi
    fi
    warn "$conf differs from what the installer wrote: kept as it is. Compare it with $SITE_CONF_PROPOSED and merge what you need."
}

# Every stop after a2ensite goes through here: a site the admin had disabled goes back to
# disabled, or the next valid reload would serve a file this run did not vouch for.
stop_apache_setup() {
    [[ -n "${SITE_WAS_DISABLED:-}" ]] && a2dissite sharebox > /dev/null 2>&1
    err "$@"
}

# True when the Apache site file $1 grants everybody the install directory: a
# "Require all granted" straight in its <Directory> (or in a <RequireAny> or <IfModule> there) wins over
# "Require valid-user". Read from the file and not asked to the running server: the site may
# be disabled, or answer on HTTPS only. An nginx file never matches.
apache_share_open() {
    awk -v dir="$INSTALL_DIR" '
        { sub(/^[ \t]+/, ""); sub(/[ \t\r]+$/, ""); line = tolower($0) }
        line ~ /^<directory[ \t]/ && !inside {
            path = $0
            sub(/^[^ \t]+[ \t]+"?/, "", path); sub(/\/?"?[ \t]*>$/, "", path)
            if (path == dir) { inside = 1; next }
        }
        !inside { next }
        # Sections that leave the rule to the whole directory; any other one narrows it.
        line ~ /^<(requireany|ifmodule)[ \t>]/ && !narrowed { next }
        line ~ /^<\// { if (narrowed) narrowed--; else if (line ~ /^<\/directory/) inside = 0; next }
        line ~ /^</ { narrowed++; next }
        line ~ /^require[ \t]+all[ \t]+granted$/ && !narrowed { open = 1 }
        END { exit !open }
    ' "$1"
}

# True when nobody uses the default site $1: it is still the file its package shipped,
# /var/www/html holds nothing but the placeholder pages of nginx and Apache, and no other
# site is enabled (without the default site, that one would answer every unknown name).
default_site_unused() {
    local sum conffiles enabled site page
    sum="$(md5sum "$1" 2>/dev/null | cut -d' ' -f1)"
    # No pipe into grep -q: it closes the pipe early and pipefail turns that into a failure.
    conffiles="$(dpkg-query -W -f='${Conffiles}\n' 2>/dev/null)"
    [[ -n "$sum" && "$conffiles" == *" $1 $sum"* ]] || return 1
    enabled="${1/sites-available/sites-enabled}"
    for site in "${enabled%/*}"/*; do
        [[ "$site" == "$enabled" || "${site##*/}" == sharebox.conf || ! -e "$site" ]] || return 1
    done
    for page in /var/www/html/* /var/www/html/.[!.]*; do
        [[ -e "$page" ]] || continue
        cmp -s "$page" /usr/share/nginx/html/index.html \
            || cmp -s "$page" /usr/share/apache2/default-site/index.html || return 1
    done
}

# True when the running web server hands a request without a host name to ShareBox. Asked
# over HTTP: which site is the default one depends on every other site file. The reload is
# not instant, hence the retries.
share_answers_by_ip() {
    for _ in 1 2 3 4 5 6; do
        [[ "$(reply_by_ip /share/)" == *'realm="ShareBox"'* ]] && return 0
        sleep 0.5
    done
    return 1
}

reply_by_ip() {
    timeout 3 bash -c 'exec 3<>/dev/tcp/127.0.0.1/80 && printf "GET $0 HTTP/1.0\r\n\r\n" >&3 && cat <&3' "$1" 2>/dev/null || true
}

# --- Root check ---
[[ $EUID -eq 0 ]] || err "This installer must be run as root (use sudo)."

# --- OS detection ---
if [[ -f /etc/os-release ]]; then
    . /etc/os-release
    OS_ID="${ID,,}"
    OS_VERSION="${VERSION_ID:-}"
else
    err "Cannot detect OS. Only Debian and Ubuntu are supported."
fi

case "$OS_ID" in
    debian|ubuntu) ;;
    *) err "Unsupported OS: $OS_ID. Only Debian and Ubuntu are supported." ;;
esac

# --- Banner ---
echo ""
echo -e "${BOLD}${YELLOW}"
echo "  ____  _                     ____            "
echo " / ___|| |__   __ _ _ __ ___| __ )  _____  __"
echo " \___ \| '_ \ / _\` | '__/ _ \  _ \ / _ \ \/ /"
echo "  ___) | | | | (_| | | |  __/ |_) | (_) >  < "
echo " |____/|_| |_|\__,_|_|  \___|____/ \___/_/\_\\"
echo -e "${NC}"
echo -e " ${BOLD}Self-hosted file sharing & streaming${NC}"
echo ""

# --- Configuration prompts ---
# Prompts read the terminal: under `curl ... | sudo bash` stdin is the script itself,
# and a plain read would swallow the script's own lines as answers.
{ : </dev/tty; } 2>/dev/null \
    || err "No terminal to ask questions on. Download the script and run it from an interactive shell: curl -fsSLO <install.sh URL> && sudo bash install.sh"
prompt() { read "$@" </dev/tty; }

INSTALL_DIR="/var/www/sharebox"
SHARE_PATH=""
ADMIN_USER=""
ADMIN_PASS=""
WEB_SERVER=""
PHP_SOCK=""

# Detect web server
if command -v nginx &>/dev/null && systemctl is-active --quiet nginx 2>/dev/null; then
    WEB_SERVER="nginx"
elif command -v apache2 &>/dev/null && systemctl is-active --quiet apache2 2>/dev/null; then
    WEB_SERVER="apache"
fi

echo -e "${BOLD}Configuration${NC}"
echo ""

# Install directory
prompt -rp "$(echo -e "${CYAN}Install directory${NC} [$INSTALL_DIR]: ")" input
INSTALL_DIR="${input:-$INSTALL_DIR}"

# Files directory
while [[ -z "$SHARE_PATH" ]]; do
    prompt -rp "$(echo -e "${CYAN}Directory to share files from${NC} (e.g. /home/user/files): ")" SHARE_PATH
    if [[ -n "$SHARE_PATH" && ! -d "$SHARE_PATH" ]]; then
        warn "Directory $SHARE_PATH does not exist."
        prompt -rp "Create it? [Y/n]: " create
        if [[ "${create,,}" != "n" ]]; then
            mkdir -p "$SHARE_PATH"
            ok "Created $SHARE_PATH"
        else
            SHARE_PATH=""
        fi
    fi
done
# Ensure trailing slash
SHARE_PATH="${SHARE_PATH%/}/"

# Admin credentials
while [[ -z "$ADMIN_USER" ]]; do
    prompt -rp "$(echo -e "${CYAN}Admin username${NC}: ")" ADMIN_USER
done
while [[ -z "$ADMIN_PASS" ]]; do
    prompt -srp "$(echo -e "${CYAN}Admin password${NC}: ")" ADMIN_PASS
    echo ""
done

# Web server choice
if [[ -z "$WEB_SERVER" ]]; then
    echo ""
    echo "Which web server do you want to use?"
    echo "  1) nginx (recommended)"
    echo "  2) Apache"
    prompt -rp "Choice [1]: " ws_choice
    case "${ws_choice:-1}" in
        2) WEB_SERVER="apache" ;;
        *) WEB_SERVER="nginx" ;;
    esac
fi

echo ""
info "Web server: $WEB_SERVER"
info "Install dir: $INSTALL_DIR"
info "Share path: $SHARE_PATH"
info "Admin user: $ADMIN_USER"
echo ""
prompt -rp "Continue? [Y/n]: " confirm
[[ "${confirm,,}" == "n" ]] && { echo "Aborted."; exit 0; }

echo ""

# ============================================================================
# STEP 1: Install dependencies
# ============================================================================
info "Installing dependencies..."
apt-get update -qq

PACKAGES=(git ffmpeg zip cron)

if [[ "$WEB_SERVER" == "nginx" ]]; then
    PACKAGES+=(nginx)
else
    PACKAGES+=(apache2)
fi

# Find PHP version (prefer 8.2, fallback to 8.3, 8.4, 8.1)
PHP_VER=""
for v in 8.2 8.3 8.4 8.1; do
    if apt-cache show "php${v}-fpm" &>/dev/null; then
        PHP_VER="$v"
        break
    fi
done

if [[ -z "$PHP_VER" ]]; then
    err "No supported PHP version found (8.1 to 8.4). Install PHP manually first."
fi

PACKAGES+=("php${PHP_VER}-fpm" "php${PHP_VER}-sqlite3" "php${PHP_VER}-mbstring" "php${PHP_VER}-curl" "php${PHP_VER}-gd")

# apache2-utils for htpasswd
if ! command -v htpasswd &>/dev/null; then
    PACKAGES+=(apache2-utils)
fi

apt-get install -y -qq "${PACKAGES[@]}" > /dev/null 2>&1
ok "Dependencies installed (PHP $PHP_VER, ffmpeg, $WEB_SERVER)"

# Detect PHP-FPM socket
PHP_SOCK="/run/php/php${PHP_VER}-fpm.sock"
if [[ ! -S "$PHP_SOCK" ]]; then
    systemctl start "php${PHP_VER}-fpm" 2>/dev/null || true
    sleep 1
fi

# ============================================================================
# STEP 2: Download ShareBox
# ============================================================================
info "Installing ShareBox..."

if [[ -d "$INSTALL_DIR/.git" ]]; then
    info "Existing install found, pulling updates..."
    cd "$INSTALL_DIR"
    git pull -q
else
    if [[ -d "$INSTALL_DIR" ]]; then
        warn "$INSTALL_DIR already exists (not a git repo). Backing up..."
        mv "$INSTALL_DIR" "${INSTALL_DIR}.bak.$(date +%s)"
    fi
    git clone -q https://github.com/ohugonnot/sharebox.git "$INSTALL_DIR"
fi

cd "$INSTALL_DIR"
ok "ShareBox installed in $INSTALL_DIR"

# ============================================================================
# STEP 3: Configuration
# ============================================================================
info "Configuring..."

# Determine XACCEL_PREFIX based on web server
if [[ "$WEB_SERVER" == "nginx" ]]; then
    XACCEL="'/internal-download'"
else
    XACCEL="''"
fi

cat > "$INSTALL_DIR/config.php" <<PHPEOF
<?php
define('BASE_PATH', '${SHARE_PATH}');
define('DB_PATH', __DIR__ . '/data/share.db');
define('XACCEL_PREFIX', ${XACCEL});
define('DL_BASE_URL', '/dl/');
PHPEOF

# Create data directory
mkdir -p "$INSTALL_DIR/data"

# Detect web server user
WEB_USER="www-data"
if id "nginx" &>/dev/null; then
    WEB_USER="nginx"
fi

chown -R "$WEB_USER:$WEB_USER" "$INSTALL_DIR/data"
chmod 750 "$INSTALL_DIR/data"

ok "Configuration written"

# ============================================================================
# STEP 4: Admin credentials (htpasswd + ShareBox account)
# ============================================================================
info "Creating admin credentials..."
# The login form behind the HTTP auth takes the same credentials. No-op when an account already exists.
ACCOUNT_EXISTED=""
runuser -u "$WEB_USER" -- "php${PHP_VER}" -r 'require "auth.php"; exit(get_db()->query("SELECT COUNT(*) FROM users")->fetchColumn() ? 0 : 1);' 2>/dev/null \
    && ACCOUNT_EXISTED=1
SHAREBOX_ADMIN_USER="$ADMIN_USER" SHAREBOX_ADMIN_PASS="$ADMIN_PASS" runuser -u "$WEB_USER" -- \
    "php${PHP_VER}" -r 'require "auth.php"; ensure_admin_exists();' \
    || err "Could not create the admin account in $INSTALL_DIR/data."
HTPASSWD_FILE="/etc/sharebox.htpasswd"
# -c would start the file over and drop the other users.
HTPASSWD_FLAGS="-b"
[[ -f "$HTPASSWD_FILE" ]] || HTPASSWD_FLAGS="-cb"
htpasswd "$HTPASSWD_FLAGS" "$HTPASSWD_FILE" "$ADMIN_USER" "$ADMIN_PASS" 2>/dev/null
chmod 640 "$HTPASSWD_FILE"
chown root:"$WEB_USER" "$HTPASSWD_FILE"
ok "Admin user '$ADMIN_USER' created"

# ============================================================================
# STEP 5: Web server configuration
# ============================================================================
info "Configuring $WEB_SERVER..."

if [[ "$WEB_SERVER" == "nginx" ]]; then

    # Find the main server block config
    NGINX_CONF="/etc/nginx/sites-available/sharebox.conf"
    NGINX_APPS_DIR="/etc/nginx/apps"

    # Check if using apps/ include pattern (swizzin-style)
    if [[ -d "$NGINX_APPS_DIR" ]] && grep -Rq "include.*apps" /etc/nginx/sites-enabled/ 2>/dev/null; then
        NGINX_CONF="$NGINX_APPS_DIR/sharebox.conf"
        info "Detected apps/ include pattern, writing to $NGINX_CONF"
    fi

    # Outside the apps/ pattern nothing includes these locations in a server block: write one.
    NGINX_SERVER_OPEN=""
    NGINX_SERVER_CLOSE=""
    if [[ "$NGINX_CONF" == "/etc/nginx/sites-available/sharebox.conf" ]]; then
        NGINX_SERVER_OPEN=$'server {\n    listen 80;\n    listen [::]:80;\n    server_name _;\n'
        NGINX_SERVER_CLOSE="}"
    fi

    write_site_conf "$NGINX_CONF" <<NGINXEOF
# ShareBox — auto-generated by installer
${NGINX_SERVER_OPEN}
# Favicon (public, no auth)
location = /share/favicon.svg {
    auth_basic off;
    alias ${INSTALL_DIR}/favicon.svg;
}

# A bare "/share" prefix would also map /share.bak.1/ to the directory next to the install dir.
location = /share {
    absolute_redirect off;
    return 301 /share/;
}

# Admin panel (protected)
location ^~ /share/ {
    absolute_redirect off;
    alias ${INSTALL_DIR}/;
    auth_basic "ShareBox";
    auth_basic_user_file ${HTPASSWD_FILE};

    location ^~ /share/data {
        deny all;
    }

    # Internal code and dotfiles are not web entry points. Keep these above the
    # .php rule: the first matching regex location wins.
    location ~ ^/share/(tools|cron|docker|handlers|views|scripts|tests|vendor|docs)/ {
        deny all;
    }

    location ~ /\. {
        deny all;
    }

    # Only these scripts are web entry points; every other .php is an include.
    location ~ ^/share/(index|admin|login|logout|ctrl|poster|api/(active_torrents|netspeed_history|quota|speed|sysinfo|torrent_stats))\.php\$ {
        # PATH_INFO: php-fpm would run the script a '.php/x' URL ends in, past the denies above.
        if (!-f \$request_filename) { return 404; }
        include fastcgi_params;
        fastcgi_pass unix:${PHP_SOCK};
        fastcgi_param SCRIPT_FILENAME \$request_filename;
    }
    location ~ \.php\$ { return 404; }

    index index.php;
    try_files \$uri \$uri/ =404;
}

# Public download URLs
location ~ "^/dl/([a-z0-9][a-z0-9-]{1,50})\$" {
    include fastcgi_params;
    fastcgi_pass unix:${PHP_SOCK};
    fastcgi_param SCRIPT_FILENAME ${INSTALL_DIR}/download.php;
    fastcgi_param QUERY_STRING token=\$1&\$args;
}

# Internal file serving (X-Accel-Redirect)
location /internal-download/ {
    internal;
    alias /;
}
${NGINX_SERVER_CLOSE}
NGINXEOF

    # If not using apps/ pattern, create symlink
    if [[ "$NGINX_CONF" == "/etc/nginx/sites-available/sharebox.conf" ]]; then
        ln -sf "$NGINX_CONF" /etc/nginx/sites-enabled/sharebox.conf
    fi
    settle_kept_site_conf "$NGINX_CONF" nginx -t
    # The stock default site is the default server on port 80 and would answer instead.
    if [[ -n "$NGINX_SERVER_OPEN" && -L /etc/nginx/sites-enabled/default && -z "$SITE_CONF_KEPT" ]] \
        && default_site_unused /etc/nginx/sites-available/default; then
        rm /etc/nginx/sites-enabled/default
    fi

    nginx -t 2>/dev/null || err "Nginx configuration test failed. Check $NGINX_CONF"
    systemctl reload nginx
    # Not in the apps/ layout: the server block is not ours and may serve HTTPS only.
    if [[ -n "$NGINX_SERVER_OPEN" ]] && ! share_answers_by_ip; then
        warn "A request for /share/ by IP address on port 80 does not get the ShareBox password prompt. When another site answers there, set server_name in $NGINX_CONF to the name ShareBox must answer on."
    fi
    ok "Nginx configured and reloaded"

else
    # Apache
    APACHE_CONF="/etc/apache2/sites-available/sharebox.conf"

    write_site_conf "$APACHE_CONF" <<APACHEEOF
# ShareBox — auto-generated by installer

<VirtualHost *:80>
    Alias /share ${INSTALL_DIR}

    # Public download URLs
    RewriteEngine On
    RewriteRule "^/dl/([a-z0-9][a-z0-9-]{1,50})\$" "/share/download.php?token=\$1" [QSA,PT]

    RedirectMatch 404 "^/share/\."

    <Directory ${INSTALL_DIR}>
        AllowOverride All

        AuthType Basic
        AuthName "ShareBox"
        AuthUserFile ${HTPASSWD_FILE}
        Require valid-user

        # Here and not with a2enconf php-fpm: that one moves every site of the server to FPM.
        <FilesMatch "\.php\$">
            SetHandler "proxy:unix:${PHP_SOCK}|fcgi://localhost"
        </FilesMatch>

        # Reached through /dl/, no auth
        <Files "download.php">
            Require all granted
        </Files>
    </Directory>
</VirtualHost>
APACHEEOF

    a2enmod rewrite proxy_fcgi setenvif > /dev/null 2>&1
    [[ -e /etc/apache2/sites-enabled/sharebox.conf ]] || SITE_WAS_DISABLED=1
    a2ensite sharebox > /dev/null 2>&1
    settle_kept_site_conf "$APACHE_CONF" apache2ctl -t
    # The stock default site is the first virtual host on port 80 and would answer instead.
    if [[ -L /etc/apache2/sites-enabled/000-default.conf && -z "$SITE_CONF_KEPT" ]] \
        && default_site_unused /etc/apache2/sites-available/000-default.conf; then
        a2dissite 000-default > /dev/null 2>&1
    fi
    apache2ctl -t 2>/dev/null || stop_apache_setup "Apache configuration test failed."
    systemctl reload apache2
    if [[ "$(reply_by_ip /share/login.php | head -n1)" == *" 200 "* ]]; then
        warn "${BOLD}/share/login.php answers without a password${NC} on port 80: check the access rules in $APACHE_CONF."
    elif ! share_answers_by_ip; then
        warn "A request for /share/ by IP address on port 80 does not get the ShareBox password prompt. When another site answers there, set ServerName in $APACHE_CONF to the name ShareBox must answer on."
    fi
    ok "Apache configured and reloaded"
fi

# ============================================================================
# STEP 6: Cron jobs
# ============================================================================
sed -e "s#/var/www/sharebox#${INSTALL_DIR}#g" -e "s# www-data # ${WEB_USER} #" \
    "$INSTALL_DIR/cron/sharebox.cron" > /etc/cron.d/sharebox
ok "Cron jobs installed in /etc/cron.d/sharebox"

# ============================================================================
# DONE
# ============================================================================
echo ""
echo -e "${GREEN}${BOLD}============================================${NC}"
echo -e "${GREEN}${BOLD}  ShareBox installed successfully!${NC}"
echo -e "${GREEN}${BOLD}============================================${NC}"
echo ""
echo -e "  ${BOLD}Admin panel:${NC}  https://your-server/share"
echo -e "  ${BOLD}Username:${NC}     $ADMIN_USER"
if [[ -n "$ACCOUNT_EXISTED" ]]; then
    echo -e "  ${BOLD}Password:${NC}     as entered for the browser prompt (HTTP auth). The login page keeps the"
    echo -e "                existing ShareBox accounts and their passwords: this run did not change them."
else
    echo -e "  ${BOLD}Password:${NC}     (as entered, asked twice: by the browser, then by the login page)"
fi
echo ""
echo -e "  ${BOLD}Install dir:${NC}  $INSTALL_DIR"
echo -e "  ${BOLD}Config:${NC}       $INSTALL_DIR/config.php"
echo -e "  ${BOLD}Sharing from:${NC} $SHARE_PATH"
echo ""
if [[ "$WEB_SERVER" == "nginx" ]]; then
    echo -e "  ${BOLD}Nginx conf:${NC}   $NGINX_CONF"
else
    echo -e "  ${BOLD}Apache conf:${NC} $APACHE_CONF"
fi
echo -e "  ${BOLD}htpasswd:${NC}     $HTPASSWD_FILE"
echo ""
echo -e "  ${YELLOW}Tip:${NC} Set up HTTPS with Let's Encrypt:"
echo -e "       sudo apt install certbot python3-certbot-${WEB_SERVER}"
echo -e "       sudo certbot --${WEB_SERVER}"
echo ""
