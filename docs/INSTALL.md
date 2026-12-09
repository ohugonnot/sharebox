# ShareBox — Installation Guide

> **New here?** Start with the [README](../README.md) for a feature overview and quick-start.  
> This guide covers every platform in detail.

---

## Table of contents

1. [Docker (recommended)](#1-docker)
2. [Raspberry Pi](#2-raspberry-pi)
3. [Synology NAS](#3-synology-nas)
4. [Unraid](#4-unraid)
5. [Bare metal — Debian / Ubuntu](#5-bare-metal--debianubuntu)
6. [Common tasks](#6-common-tasks)

---

## 1. Docker

The fastest way to get running on any machine with Docker installed.

### Quick start

```bash
git clone https://github.com/ohugonnot/sharebox.git && cd sharebox
docker compose up -d
```

```bash
docker compose logs sharebox | grep -i password
```

Open `http://<ip>:8080` (it redirects to `/share/`) and log in as `admin` with the password printed in the logs.  
No demo content is created by default; mount your own media (next section) **before the first start**.

The password is only printed in the logs at first start, and recreating the container (`docker compose up -d` after a change) loses that log. If you missed it, read the copy saved in the data volume:

```bash
docker compose exec sharebox cat /data/initial-admin-password
```

### Defaults

| Setting | Default | Notes |
|---|---|---|
| `SHAREBOX_DEMO_DATA` | `false` | Demo media is only shared if the marker file `$MEDIA_DIR/.sharebox-demo` exists, never on real media |
| `SHAREBOX_ADMIN_PASS` | random | If unset, 16 hex characters are generated and printed in a banner in `docker logs`, at first start only |
| Weak password | refused | `changeme`, `sharebox`, `admin`, `password`, or fewer than 8 characters: the container exits with code 1 at first start; later starts only log a warning |
| `SHAREBOX_PORT` | `8080` | Host port, used as `${SHAREBOX_PORT:-8080}` in `docker-compose.yml` |
| `SHAREBOX_TRUSTED_PROXIES` | unset | Comma-separated IPs or CIDRs of your reverse proxy. Only then is the client address read from `X-Forwarded-For` (see the reverse proxy section) |
| `PUID` / `PGID` | unset | Optional; match the host owner of bind-mounted `/data` and media |
| Healthcheck | built into the image | `docker ps` shows `healthy` once the app answers |
| `/data` | named volume | Database and poster cache; see the bind mount alternative below |

The generated password is printed once, at first start. Read it with `docker compose logs sharebox | grep -i password`; it is also saved (root-only, mode 0600) in `/data/initial-admin-password`, which survives container recreation. Once the admin password has been changed, the next container start deletes that file.

### Use your own media

Edit `docker-compose.yml` before starting:

```yaml
services:
  sharebox:
    build: .
    ports:
      - "${SHAREBOX_PORT:-8080}:80"
    volumes:
      - sharebox-data:/data
      - /path/to/your/media:/media:ro   # <-- your media directory (read-only)
    environment:
      - SHAREBOX_ADMIN_USER=admin
      - SHAREBOX_ADMIN_PASS=choose-a-strong-password   # optional: random if omitted
      - SHAREBOX_TMDB_API_KEY=your_tmdb_api_key
    restart: unless-stopped

volumes:
  sharebox-data:
```

The `sharebox-data` named volume holds the SQLite database and poster cache — it persists across container restarts and rebuilds.

### Bind mount for `/data` (NAS)

To keep the data in a folder you can see and back up, replace the named volume with a path:

```yaml
    volumes:
      - /volume1/docker/sharebox/data:/data
      - /volume1/Media:/media:ro
```

and remove the `volumes: sharebox-data:` block at the bottom. Create the folder first. If the container cannot write to it, set `PUID` / `PGID` to the owner of the folder.

### Prebuilt image (ghcr)

Images are published to `ghcr.io/ohugonnot/sharebox` for `linux/amd64` and `linux/arm64`. `latest` follows `master`; version tags and `sha-…` tags are also pushed. To use it instead of building, replace `build: .` with `image: ghcr.io/ohugonnot/sharebox:latest` in `docker-compose.yml`.

The `ghcr.io` package must be **public** for the Synology and Unraid guides (which pull the image without credentials). A package is private by default after its first publication: set it to public in the GitHub package settings.

### Reproduce the public demo

Keep this out of git: create a local `docker-compose.override.yml` next to `docker-compose.yml`. Compose reads it automatically.

```yaml
services:
  sharebox:
    ports: !override
      - "127.0.0.1:8080:80"      # only a local reverse proxy can reach it
    environment:
      - SHAREBOX_ADMIN_USER=admin
      - SHAREBOX_ADMIN_PASS=demo-password-here
      - SHAREBOX_DEMO_DATA=true
```

**Pitfall:** `ports` lists from an override are *merged* with those of the base file, so without `!override` (or `!reset`) the container would also keep the public `8080:80` mapping. Always check the final result:

```bash
docker compose config | grep -A3 ports
```

Only `127.0.0.1:8080` must appear. Set `SHAREBOX_DEMO_DATA=true` explicitly; it is `false` by default. Use a strong password: the demo is public. `!override` needs a recent Docker Compose v2.

<details>
<summary>All environment variables</summary>

| Variable | Default | Description |
|---|---|---|
| `SHAREBOX_ADMIN_USER` | `admin` | Admin panel username |
| `SHAREBOX_ADMIN_PASS` | *(random)* | Admin panel password; if unset, generated and logged once |
| `SHAREBOX_MEDIA_DIR` | `/media/` | Media path inside the container |
| `SHAREBOX_TMDB_API_KEY` | *(none)* | TMDB API key for poster grid |
| `SHAREBOX_DEMO_DATA` | `false` | Seed sample media on first start (shared only if `$MEDIA_DIR/.sharebox-demo` exists) |
| `SHAREBOX_PORT` | `8080` | Host port published by `docker-compose.yml` |
| `PUID` / `PGID` | *(unset)* | Optional user and group IDs |
| `SHAREBOX_STREAM_MAX_CONCURRENT` | `4` | Max simultaneous ffmpeg processes |
| `SHAREBOX_STREAM_REMUX_MODE` | *(unset = off)* | Remux for H.264 MKV: `off`, `optin` (`?remux=1`) or `on`; wins over the legacy switch below |
| `SHAREBOX_STREAM_REMUX_ENABLED` | `false` | Legacy: `true` is the same as mode `on` |
| `SHAREBOX_BANDWIDTH_QUOTA_TB` | `100` | Monthly bandwidth quota for dashboard |

</details>

### Updating

```bash
docker compose pull   # or: docker compose build --pull
docker compose up -d
```

Your data volume is untouched.

### Reverse proxy + HTTPS (nginx + Let's Encrypt)

<details>
<summary>nginx config with Certbot</summary>

Install certbot: `sudo apt install certbot python3-certbot-nginx`

Create `/etc/nginx/sites-available/sharebox`:

```nginx
server {
    listen 80;
    server_name your.domain.com;

    # Admin panel (HTTP basic auth)
    location ^~ /share {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_buffering off;
        proxy_read_timeout 3600s;   # long for transcoding
    }

    # Public download URLs
    location ^~ /dl/ {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_buffering off;
        proxy_read_timeout 3600s;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/sharebox /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
sudo certbot --nginx -d your.domain.com
```

Behind a proxy, every visitor reaches ShareBox from the proxy's address, so the login and share-password lockouts (per client address) would hit everybody at once. Start the container with `SHAREBOX_TRUSTED_PROXIES` set to the address the proxy connects from (for example `172.18.0.1`, or `127.0.0.1` for a proxy on the same host with host networking): ShareBox then reads the client address from `X-Forwarded-For`, and only when the request comes from one of those addresses. Every proxied location must set `X-Forwarded-For` as in the snippet above (`/share` and `/dl/`): a location that does not lets the client's own header through, and that client can then pick its own address and dodge the `/dl/` share-password lockout. Leave it unset if clients reach the container directly: a client could otherwise choose its own address.

</details>

---

## 2. Raspberry Pi

ShareBox runs fine on a Pi 4. Transcoding is CPU-heavy — keep expectations realistic:
- **2 GB RAM**: browsing and native/HLS playback work well, transcoding is slow
- **4 GB RAM**: comfortable for 1-2 concurrent transcodes at 480p-720p
- **USB 3 SSD**: strongly recommended over SD card for media and the SQLite database

### OS

Use **Raspberry Pi OS Lite 64-bit** (Debian Bookworm base). The 64-bit image is required for modern PHP packages.

### Install dependencies

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y nginx ffmpeg php-fpm php-sqlite3 php-mbstring php-curl php-gd git zip apache2-utils
```

> The unversioned `php-*` packages install the PHP of the distribution: 8.2 on Bookworm, 8.4 on Trixie.

### Clone and configure

```bash
sudo git clone https://github.com/ohugonnot/sharebox.git /var/www/sharebox
sudo cp /var/www/sharebox/config.example.php /var/www/sharebox/config.php
sudo nano /var/www/sharebox/config.php
```

Minimal `config.php`:

```php
<?php
define('BASE_PATH', '/mnt/media/');   // path to your media
define('DB_PATH', __DIR__ . '/data/share.db');
define('XACCEL_PREFIX', '/internal-download');
define('DL_BASE_URL', '/dl/');
```

```bash
sudo mkdir -p /var/www/sharebox/data
sudo chown www-data:www-data /var/www/sharebox/data
sudo chmod 750 /var/www/sharebox/data
```

### Admin password

```bash
sudo htpasswd -c /etc/sharebox.htpasswd admin
```

> **Two authentication modes.** ShareBox ships with a built-in **session login**
> (the `/share/login.php` form — the default for the Docker image, no web-server
> auth needed). Alternatively, you can put **HTTP auth at the reverse proxy**
> (Basic via `htpasswd` as above, or Digest) and let ShareBox trust the
> authenticated identity through a header — set `TRUSTED_AUTH_HEADER` (e.g.
> `REMOTE_USER`) in `config.php`. The `htpasswd` step below is only needed for
> this proxy-auth mode. If a logged-in username matches `ADMIN_USER`, it gets the
> `admin` role; everyone else is a regular `user`.
>
> Wire the header only where the proxy has authenticated the request: set
> `fastcgi_param REMOTE_USER $remote_user;` inside the `auth_basic` location, and
> leave it empty (or unset) in the public `/dl/` location. Anywhere the header can
> be set by the client or left over from another location, a visitor can pick
> their own identity.

### Nginx config

Create `/etc/nginx/sites-available/sharebox`:

```nginx
server {
    listen 80;
    server_name _;   # replace with hostname or IP

    include /var/www/sharebox/nginx.conf.example;
}
```

Or add the include inside your existing default server block, then:

```bash
sudo ln -s /etc/nginx/sites-available/sharebox /etc/nginx/sites-enabled/
sudo rm /etc/nginx/sites-enabled/default   # the stock site would answer instead; skip if you edited it above
sudo nginx -t && sudo systemctl reload nginx
```

### External USB drive for media

```bash
# Find your drive
lsblk

# Create mount point and add to /etc/fstab (persistent mount)
sudo mkdir /mnt/media
sudo blkid /dev/sda1   # note the UUID

# Add to /etc/fstab:
# UUID=xxxx-xxxx  /mnt/media  exfat  defaults,nofail  0  2
# (use ntfs-3g, exfat, or ext4 depending on your drive format)
sudo mount -a
```

Set `BASE_PATH` in `config.php` to `/mnt/media/`.

### Performance tips for Pi

- **Disable remux** (already off by default): `define('STREAM_REMUX_MODE', 'off');`
- **Lower max concurrent streams**: `define('STREAM_MAX_CONCURRENT', 1);` on 2 GB Pi
- **Reduce encoding quality** for faster transcoding: `define('FFMPEG_PRESET', 'ultrafast'); define('FFMPEG_CRF', 28);`
- **H.264 content plays natively** — zero CPU. Transcode only triggers for HEVC/AV1.

---

## 3. Synology NAS

Use **Container Manager** (Docker-based, available on DS920+ and newer with DSM 7.2+).

### Step-by-step

1. Open **Container Manager** > **Project** > **Create**
2. Choose a project name: `sharebox`
3. Set the path to a shared folder, e.g. `/docker/sharebox`, and create a `data` folder inside it (File Station)
4. Paste this `docker-compose.yml`, with `PUID` and `PGID` set to the IDs of the NAS user who owns your media files. Over SSH, `id` shows yours and `ls -ln /volume1/Media` shows the owner of the files (enable SSH in **Control Panel > Terminal & SNMP**). The first admin account is usually `1026`, and the `users` group is `100`. If they differ or show `0`, use yours from `id`, as long as you can open the media folder in File Station (`0` is ignored). Without them the app runs as UID 82: a media folder closed to other users looks empty, and `data` ends up owned by a user that does not exist on the NAS.

```yaml
services:
  sharebox:
    image: ghcr.io/ohugonnot/sharebox:latest
    ports:
      - "${SHAREBOX_PORT:-8080}:80"
    volumes:
      - /volume1/docker/sharebox/data:/data
      - /volume1/Media:/media:ro        # your Synology media folder
    environment:
      - PUID=1026                       # owner of your media files (never 0)
      - PGID=100                        # their group
      - SHAREBOX_ADMIN_USER=admin
      - SHAREBOX_ADMIN_PASS=choose-a-strong-password   # optional: random if omitted
      - SHAREBOX_TMDB_API_KEY=your_key
    restart: unless-stopped
```

The image is multi-arch (amd64 and arm64) and has a built-in healthcheck. If `SHAREBOX_ADMIN_PASS` is omitted, read the generated password in the container's logs. It is also saved on the first start in `/volume1/docker/sharebox/data/initial-admin-password` (`sudo cat` it over SSH). Already started once without `PUID`/`PGID`? Stop the project; if it was already in use, run `sudo chown -R 1026:100 /volume1/docker/sharebox/data` (your own IDs); then add them to the YAML, Save, and **Build** again.

5. Click **Build** — Container Manager pulls the image and starts the container.
6. Access at `http://NAS-IP:8080/share`

### Volume mapping

| Container path | Map to | Purpose |
|---|---|---|
| `/data` | `/volume1/docker/sharebox/data` | Database + poster cache |
| `/media` | `/volume1/Media` (or wherever your files live) | Media files (read-only) |

### Port forwarding (for external access)

In DSM: **Control Panel > External Access > Router Configuration** — forward external port 443 to the NAS, then set up a reverse proxy in **Application Portal > Reverse Proxy** pointing to `localhost:8080`.

---

## 4. Unraid

### Via the template (Community Applications listing pending)

ShareBox is not listed in the Apps tab yet. Until it is, install it from its template:

1. Open the Unraid terminal (the `>_` icon at the top right) and save the template as one of your own:
   ```bash
   mkdir -p /boot/config/plugins/dockerMan/templates-user
   wget -O /boot/config/plugins/dockerMan/templates-user/my-sharebox.xml \
     https://raw.githubusercontent.com/ohugonnot/sharebox/master/templates/sharebox.xml
   ```
2. Open the **Docker** tab, click **Add Container**, and pick **sharebox** in the **Template** list.
3. Set **Media** to your Unraid share (e.g. `/mnt/user/Media`), then check **Data** (`/mnt/user/appdata/sharebox`) and **Web UI port** (`8080`, or any free port).
4. Click **Apply**. The container starts. With a blank **Admin password**, the random one is in the container log (Docker tab, click the ShareBox icon, then **Logs**) and in `/mnt/user/appdata/sharebox/initial-admin-password` (`cat` it from the terminal). The user is `admin`, or the **Admin user** value if you changed it. The password field is read on the very first start only: change the password later in the web UI.
5. Click the ShareBox icon and choose **WebUI** to open `http://<server>:<port>/share/`.

Once ShareBox is listed in the Apps tab, you can search for `sharebox` there instead.

### Manual Docker template

You can also fill the same fields by hand:

| Field | Value |
|---|---|
| Name | `sharebox` |
| Repository | `ghcr.io/ohugonnot/sharebox:latest` |
| Port mapping | `8080 → 80` |
| Architecture | amd64 and arm64 (same tag) |
| Volume: data | `/mnt/user/appdata/sharebox` → `/data` |
| Volume: media | `/mnt/user/Media` → `/media` (read-only) |
| Env: `PUID` | `99` (`nobody`, the owner of Unraid shares) |
| Env: `PGID` | `100` (`users`) |
| Env: `SHAREBOX_ADMIN_PASS` | a strong password (optional; random and logged once if omitted) |
| Env: `SHAREBOX_TMDB_API_KEY` | your key |

---

## 5. Bare metal — Debian/Ubuntu

### One-line installer (easiest)

```bash
curl -fsSL https://raw.githubusercontent.com/ohugonnot/sharebox/master/install.sh | sudo bash
```

Prompts for media path, admin credentials, and web server choice. It needs a terminal (no unattended mode): with `curl ... | sudo bash` the questions are read from `/dev/tty`, and without one it stops with an error. Installs everything and configures nginx or Apache automatically, with the cron jobs. Tested on Debian 12 (PHP 8.2) and Debian 13 (PHP 8.4).

The installer disables the default site of nginx or Apache only while nobody uses it (the unmodified file of the package, nothing but the placeholder page in `/var/www/html`, and no other site enabled), so that ShareBox answers on port 80. A default site you use stays, like every other site. At the end the installer asks the web server for `/share/` without a host name, and when another site answers it tells you to set the server name in its own file. On Apache, it also warns in bold when `/share/login.php` answers there without a password. On Apache, PHP-FPM is wired to ShareBox alone: the other sites keep the PHP setup they had.

It can be run again. The installer records a checksum of the site file it writes in `/var/lib/sharebox/`. A file that still matches it is replaced by the new version. A file changed since (server name, HTTPS) is kept, and the new version is written to `/var/lib/sharebox/proposed/` for you to compare. A file left by an older installer has no checksum: it is kept too, with two exceptions: the web server refuses the configuration with it, or it is an Apache file with a `Require all granted` directly in the `<Directory>` of the install directory (or in a `<RequireAny>` or `<IfModule>` there), which lets anyone reach `/share/` without the browser password (the Apache file of older installers did that). The new version then takes over when the web server accepts it, and the old file moves to `/var/lib/sharebox/replaced/`: merge back from it what you had added (HTTPS, server name). When the web server refuses the new version, the installer stops with an error and leaves the old file in place: fix it by hand from `/var/lib/sharebox/proposed/`. The other users of `/etc/sharebox.htpasswd` are kept, and so are the existing ShareBox accounts and their passwords: a new password typed on a second run only changes the one the browser asks for.

### First admin password

The installer creates the admin account with the username and password you typed. They are asked twice: by the browser (HTTP auth in front of `/share`), then by the login page.

With the manual installation below, the first visit to the login page creates `admin` with a random password (unless `SHAREBOX_ADMIN_USER` and `SHAREBOX_ADMIN_PASS` are set). It is written to `data/initial-admin-password` next to `share.db` (mode 0600, not in the web server log): `sudo cat /var/www/sharebox/data/initial-admin-password`. The file is deleted once the admin password has been changed.

### Manual installation

```bash
# The unversioned php-* packages install the PHP of the distribution (8.2 on Debian 12, 8.4 on Debian 13)
sudo apt install -y git ffmpeg zip cron nginx php-fpm php-sqlite3 php-mbstring php-curl php-gd apache2-utils

sudo git clone https://github.com/ohugonnot/sharebox.git /var/www/sharebox
sudo cp /var/www/sharebox/config.example.php /var/www/sharebox/config.php
# Edit config.php: set BASE_PATH, XACCEL_PREFIX, optionally TMDB_API_KEY

sudo mkdir -p /var/www/sharebox/data
sudo chown www-data:www-data /var/www/sharebox/data
sudo chmod 750 /var/www/sharebox/data

sudo htpasswd -c /etc/sharebox.htpasswd admin
```

<details>
<summary>Nginx config (full server block)</summary>

Create `/etc/nginx/sites-available/sharebox.conf`:

```nginx
server {
    listen 80;
    server_name your.domain.com;

    location = /share/favicon.svg {
        auth_basic off;
        alias /var/www/sharebox/favicon.svg;
    }

    # A bare "/share" prefix would also map /share.bak.1/ to the directory next to the install dir.
    location = /share {
        absolute_redirect off;
        return 301 /share/;
    }

    location ^~ /share/ {
        absolute_redirect off;
        alias /var/www/sharebox/;
        auth_basic "ShareBox";
        auth_basic_user_file /etc/sharebox.htpasswd;

        location ^~ /share/data { deny all; }

        # Internal code and dotfiles are not web entry points. Keep these above the
        # .php rule: the first matching regex location wins.
        location ~ ^/share/(tools|cron|docker|handlers|views|scripts|tests|vendor|docs)/ { deny all; }
        location ~ /\. { deny all; }

        # Only these scripts are web entry points; every other .php is an include.
        location ~ ^/share/(index|admin|login|logout|ctrl|poster|api/(active_torrents|netspeed_history|quota|speed|sysinfo|torrent_stats))\.php$ {
            # PATH_INFO: php-fpm would run the script a '.php/x' URL ends in, past the denies above.
            if (!-f $request_filename) { return 404; }
            include fastcgi_params;
            # Debian and Ubuntu point this socket at the installed PHP version.
            fastcgi_pass unix:/run/php/php-fpm.sock;
            fastcgi_param SCRIPT_FILENAME $request_filename;
        }
        location ~ \.php$ { return 404; }

        index index.php;
        try_files $uri $uri/ =404;
    }

    location ~ "^/dl/([a-z0-9][a-z0-9-]{1,50})$" {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php-fpm.sock;
        fastcgi_param SCRIPT_FILENAME /var/www/sharebox/download.php;
        fastcgi_param QUERY_STRING token=$1&$args;
    }

    location /internal-download/ {
        internal;
        alias /;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/sharebox.conf /etc/nginx/sites-enabled/
# Reaching the server by IP, or by a name other than server_name? The stock site would answer instead:
sudo rm /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
```

</details>

<details>
<summary>Apache config</summary>

> **Less tested variant.** nginx or Docker is the supported setup: the nginx
> config has been attacked, this one has not. On Apache, include-only `.php`
> files (`functions.php`, `db.php`, ...) stay directly reachable behind the HTTP
> auth. Check that `/share/data/share.db`, `/share/config.php` and
> `/share/.git/config` answer 401, 403 or 404 before exposing it.

Install `apache2` instead of `nginx` in the first command, then create
`/etc/apache2/sites-available/sharebox.conf`:

```apache
<VirtualHost *:80>
    Alias /share /var/www/sharebox

    # Public download URLs
    RewriteEngine On
    RewriteRule "^/dl/([a-z0-9][a-z0-9-]{1,50})$" "/share/download.php?token=$1" [QSA,PT]

    RedirectMatch 404 "^/share/\."

    <Directory /var/www/sharebox>
        AllowOverride All

        AuthType Basic
        AuthName "ShareBox"
        AuthUserFile /etc/sharebox.htpasswd
        Require valid-user

        # Here and not with a2enconf php-fpm: that one moves every site of the server to FPM.
        # Debian and Ubuntu point this socket at the installed PHP version.
        <FilesMatch "\.php$">
            SetHandler "proxy:unix:/run/php/php-fpm.sock|fcgi://localhost"
        </FilesMatch>

        # Reached through /dl/, no auth
        <Files "download.php">
            Require all granted
        </Files>
    </Directory>
</VirtualHost>
```

In `config.php`, set `define('XACCEL_PREFIX', '');` — Apache doesn't support X-Accel-Redirect.

```bash
sudo a2enmod rewrite proxy_fcgi setenvif
sudo a2ensite sharebox
# Reaching the server by IP, or by a name with no ServerName here? The stock site would answer instead:
sudo a2dissite 000-default
sudo systemctl reload apache2
```

</details>

### Cron jobs

```bash
sudo cp /var/www/sharebox/cron/sharebox.cron /etc/cron.d/sharebox
# Edit paths if your install dir is different from /var/www/sharebox
```

The installer does this for you; the step is for the manual installation.

This sets up:
- Network speed recording (every minute, for dashboard graph)
- Passive SQLite backup to `share.db.bak` (hourly)
- HLS temp directory cleanup (every 15 min)
- SQLite cache pruning (daily at 4 AM)

### Log rotation

ShareBox rotates its own logs at 5 MB and keeps 3 copies. To rotate them with logrotate instead (weekly, compressed):

```bash
sudo cp /var/www/sharebox/docs/sharebox.logrotate.example /etc/logrotate.d/sharebox
# Edit the path and the user if your install differs from /var/www/sharebox and www-data
```

---

## 6. Common tasks

### Getting a TMDB API key

TMDB is free for personal use.

1. Create an account at [themoviedb.org](https://www.themoviedb.org/signup)
2. Go to **Settings > API > Create > Developer**
3. Fill in the form (app name: "ShareBox personal", use: personal)
4. Copy the **API Read Access Token** (the long v4 token) — or the shorter **API Key (v3)**
5. Set it in `config.php`: `define('TMDB_API_KEY', 'your_key');`  
   Or as a Docker env var: `SHAREBOX_TMDB_API_KEY=your_key`

Without a TMDB key, the grid view shows letter placeholders instead of posters. Everything else works normally.

### Setting up HTTPS (Let's Encrypt)

```bash
# For nginx:
sudo apt install certbot python3-certbot-nginx
sudo certbot --nginx -d your.domain.com

# For Apache:
sudo apt install certbot python3-certbot-apache
sudo certbot --apache -d your.domain.com
```

Certbot auto-renews via a systemd timer — nothing else to configure.

### Updating ShareBox

**Docker:**
```bash
docker compose pull && docker compose up -d
```

**Bare metal / Pi:**
```bash
cd /var/www/sharebox
sudo git pull
sudo systemctl reload nginx   # or apache2
```

No database migrations needed — the schema is auto-updated on first use.

### Backup strategy

Only one directory matters: **`data/`** (or the Docker volume mapped to `/data`).

It contains:
- `share.db` — SQLite database (links, passwords, settings)
- Poster cache

```bash
# Simple backup
cp -r /var/www/sharebox/data /backup/sharebox-$(date +%Y%m%d)

# Or for Docker:
docker run --rm -v sharebox-data:/data -v /backup:/out alpine \
  tar czf /out/sharebox-$(date +%Y%m%d).tar.gz /data
```

`config.php` and your media files are not touched by ShareBox — back up config.php separately if you've customized it.

### Troubleshooting

**Blank page / 500 error**
```bash
# Check PHP-FPM is running
sudo systemctl status 'php*-fpm'

# Check permissions on data/
ls -la /var/www/sharebox/data   # should be owned by www-data
```

**Transcoding is very slow**
- Check which mode is being used (shown in the player debug overlay, hold Shift+D)
- Native and remux are fast; transcode (HEVC/AV1 → H.264) is CPU-intensive
- Lower quality: `define('FFMPEG_PRESET', 'ultrafast'); define('FFMPEG_CRF', 28);`

**Posters not loading**
- Verify your TMDB API key is valid: `curl "https://api.themoviedb.org/3/search/movie?api_key=YOUR_KEY&query=batman"`
- Check PHP can reach the internet: `php -r "echo file_get_contents('https://api.themoviedb.org');"`

**Subtitles not showing**
- Supported: SRT, ASS/SSA (converted to WebVTT), PGS/VOBSUB (burned in)
- ffprobe must be installed alongside ffmpeg: `ffprobe -version`

**Download links expire unexpectedly**
- Check the expiration date set when creating the link in the admin panel
- Links with no expiration never expire

**`data/` directory is not writable**
```bash
sudo chown -R www-data:www-data /var/www/sharebox/data
sudo chmod 750 /var/www/sharebox/data
```

---

Found an issue with this guide? [Open an issue](https://github.com/ohugonnot/sharebox/issues) or submit a PR — contributions are welcome.
