# ShareBox

**A lightweight, self-hosted alternative to Plex, Jellyfin, and Emby.**

Stream your media library instantly -- no library scan, no database server, no plugins. Just point at your files and share.

[![CI](https://github.com/ohugonnot/sharebox/actions/workflows/tests.yml/badge.svg)](https://github.com/ohugonnot/sharebox/actions/workflows/tests.yml)
[![E2E](https://github.com/ohugonnot/sharebox/actions/workflows/e2e.yml/badge.svg)](https://github.com/ohugonnot/sharebox/actions/workflows/e2e.yml)
![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)
![SQLite](https://img.shields.io/badge/SQLite-003B57?logo=sqlite&logoColor=white)
![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)

![Netflix-style grid view](docs/screenshots/sharebox-grid-demo.gif)

**[Try the live demo](https://demo.anime-sanctuary.net/dl/browse?p=Films&view=grid)**: a read-only share view, Netflix-style grid with TMDB posters, series, movies and anime. Want the admin panel too? Run your own in three steps: [Quick Start](#quick-start).

## Quick Start

**1. Start it**, with your media folder in place of `/path/to/your/media`:

```bash
docker run -d --name sharebox -p 8080:80 \
  -v sharebox-data:/data \
  -v /path/to/your/media:/media:ro \
  ghcr.io/ohugonnot/sharebox:latest
```

**2. Read the admin password.** `docker logs sharebox` prints it once, at first start:

```
==============================================================
 ShareBox - first start
   URL           : http://<host>:<port>/share/
   User          : admin
   Password      : b236781d3e98e557
   (also saved in /data/initial-admin-password)
 Nothing is shared yet: create a link in /share.
==============================================================
```

Missed it? `docker exec sharebox cat /data/initial-admin-password`.

**3. Open `http://<server-ip>:8080/share/`** and log in as `admin` with that password. You land on the file browser of your media folder. To share a file, click the share icon next to it (tooltip *Partager*, "share"), then **Créer le lien** ("create link"). You get a link like `http://192.168.1.20:8080/dl/my-movie-2024-i0nxqetu9nw4` that plays in any browser, no account needed. The link starts with the address you opened: `localhost` only works on your machine, a home-network IP (like `192.168.x.x`) only on that network, and a public IP everywhere. For anything beyond a quick test, put it behind HTTPS on a domain ([Behind a reverse proxy](#behind-a-reverse-proxy)): the admin password would otherwise travel in clear text.

The interface is in French for now. Prefer `docker compose`, a NAS, or no Docker at all? See [Installation](#installation).

## Why I built this

I wanted to send a movie link to someone. That's it.

Plex wanted me to set up a media library, scan my files, create user accounts, install plugins. Jellyfin was lighter but still wanted a library scan and metadata agents. Emby wanted a subscription. All I needed was: point at a file, get a link, let them watch.

So I built ShareBox -- a single PHP app with zero external dependencies. No framework, no accounts to create, no media library to pre-scan. You share a link, they click play, ffmpeg transcodes on the fly. It runs on a $5 VPS with 256 MB of RAM, a Raspberry Pi 4, or a Synology NAS.

## How it compares

| | ShareBox | Plex | Jellyfin | Emby |
|---|---|---|---|---|
| **Setup time** | 30 seconds | 15-30 min | 10-20 min | 10-20 min |
| **Setup** | One `docker run` | Library + agents + accounts | Library + metadata | Library + metadata |
| **Dependencies** | PHP + ffmpeg + SQLite | Plex Media Server, bundled database | .NET, bundled SQLite | .NET, bundled SQLite |
| **Media library scan** | None -- your filesystem | Required (hours for large libraries) | Required | Required |
| **Browse UI** | Netflix-style poster grid | Library grid | Library grid | Library grid |
| **File sharing** | Built-in: link + password + expiry | Not built-in | Not built-in | Not built-in |
| **RAM usage** | ~25 MB idle, ~50 MB streaming | 500 MB - 2 GB+ | 300 MB - 1 GB+ | 300 MB - 1 GB+ |
| **Runs on Raspberry Pi** | Yes (Pi 4, 2 GB) | Barely | Yes (Pi 4, 4 GB) | Yes (Pi 4, 4 GB) |
| **Cost** | Free (MIT) | Freemium ($5/mo) | Free (GPL) | Freemium ($5/mo) |
| **User accounts required** | No | Yes | Yes | Yes |

**TL;DR:** If you just want to share files and stream videos without maintaining a media library, ShareBox is the simplest option. If you need multi-device sync, live TV, or music management, Jellyfin or Plex are better fits.

## Features

**Grid View** -- Netflix-style poster grid powered by TMDB. Series display with season posters, movies as individual cards. AI-powered title matching (Claude Haiku) for messy filenames. Manual poster picker for corrections. Hover for plot synopsis.

![Series Grid](docs/screenshots/gundam-grid.png)

**Streaming** -- 3 modes selected automatically via ffprobe:
- **Native** for H.264/MP4 (zero CPU)
- **Remux** for H.264/MKV (video copy, audio transcode to AAC) -- opt-in, see [Remux](#remux)
- **Transcode** for HEVC/AV1 (libx264 ultrafast on the fly)

**GPU Transcoding** -- auto-detected. Intel VAAPI, NVIDIA NVENC, Raspberry Pi V4L2M2M. Falls back to software if no GPU. See [docs/GPU.md](docs/GPU.md).

**Player** -- custom JS video player with keyboard shortcuts, subtitle overlay (SRT/ASS -> WebVTT, every text track pre-cached in the background by a single ffmpeg pass), PGS/VOBSUB burn-in, multi-audio track selection, quality picker (480p-1080p), episode navigation with auto-next, resume playback, Picture-in-Picture, iOS Safari HLS support.

![Player in action](https://github.com/ohugonnot/sharebox/releases/download/v1.0.0/sharebox-demo.gif)

**Reader** -- PDF reader (pdf.js) for folders of books: library with filter and sort, page and zoom controls, reading position kept in the browser. A « Lire » button appears on book rows, and a « Bibliothèque » shortcut on folders with 2+ books. EPUB is off for now (`READER_EPUB_ENABLED`, needs foliate-js, not shipped yet).

**Audiobook / album player** -- folders with 2+ audio tracks (mp3, m4a, m4b, flac, ogg, opus, aac, wav) get an « Écouter » button: one page with the track list in natural order, the cover (`cover.*`, `folder.*`, `front.*` or the first image), and resume per folder. Detection works on names already listed (no extra disk access); a folder with any video stays a video folder.

**Sharing** -- human-readable URLs (`/dl/batman-begins-2005-x7k2`), optional password (bcrypt), expiration, folder browsing with ZIP download, QR codes, email sharing.

**Admin** -- file browser, link management, system dashboard (CPU, RAM, disk, network, temperatures, torrent activity via rtorrent SCGI).

**Under the hood** -- `flock`-based concurrency control for ffmpeg processes, SQLite probe/subtitle caching, stall watchdog with exponential backoff, keyframe-accurate seek correction, vmtouch page-cache warming.

![Admin Panel](https://i.postimg.cc/dsFd7Cgz/image.png)

## Remux

Remux copies the H.264 video of an MKV into MP4 (`-c:v copy`) and transcodes only the audio to AAC: almost no CPU, but the source bitrate goes out, so it counts against the bandwidth quota.

**How it works.** A copied video can only start on a keyframe. With `-ss` ffmpeg restarts from the previous keyframe, which used to put the picture 2 to 10 s before the sound (this was the real cause of the old "A/V desync", not DTS/AC3 audio). The server now probes the keyframe with `ffprobe -read_intervals` and announces it (`handlers/keyframe.php`); the player sets its time origin (`S.offset`) on that keyframe, and the sound is opened on a separate input shifted with `-itsoffset` so both start together.

**Mode.** `STREAM_REMUX_MODE` in `config.php` (Docker: `SHAREBOX_STREAM_REMUX_MODE`):
- `off` (default): the server refuses `stream=remux`; nothing changes for existing installs.
- `optin`: only browsers that asked for it use remux, with `?remux=1` in the URL or `localStorage.sb_remux = '1'`.
- `on`: remux is the default for eligible files (H.264 8-bit, no burnt-in subtitle, bitrate under `STREAM_REMUX_MAX_KBPS`, 12000 kb/s by default).

The old boolean `STREAM_REMUX_ENABLED` (Docker: `SHAREBOX_STREAM_REMUX_ENABLED`) still works (`true` means `on`) but `STREAM_REMUX_MODE` wins when both are set.

**Order of choice.** native, then remux, then transcode. If a start fails (probe slot busy, no keyframe found in 4 s, ffmpeg error), the player falls back to the next method for that start only; the file's saved mode is not changed. "Original (remux)" in the quality menu brings the remux back after a fallback.

**Undeclared B-frames.** Some H.264 MKV files use B-frames that their header does not declare, which makes a copied stream stutter or desync. These are repaired on the fly (`-strict:v strict` plus a `setts` bitstream filter shifting the dts); the stream then announces a small start delay.

**Known limits.**
- HEVC and AV1 are never remuxed (transcoded).
- Files with an inconsistent frame rate (for example 1080i HDTV captures) are transcoded instead of remuxed.
- The AAC audio starts about 21 ms late (encoder priming).
- When the first keyframe is late, a start at 0 begins on that keyframe.
- Safari on iOS uses HLS and never remuxes.

## Contributing

ShareBox works, but there's room to improve. If you're into PHP, ffmpeg, or browser video -- here's where help would be useful:

**Remux** is opt-in and still young -- real-world reports on unusual MKV files are welcome (see [Remux](#remux) above).

**Other areas where PRs are welcome:**
- Feature toggles -- ability to disable streaming, subtitles, or the dashboard from `config.php`
- Extract hardcoded values (CRF, quality presets, timeouts) into configuration
- HLS improvements -- seek within an existing HLS session instead of restarting ffmpeg
- WebVTT subtitle styling (font size, position, colors)

No CONTRIBUTING.md, no issue templates. Just open a PR or an issue, keep it simple.

## Installation

> **Detailed guides** for Raspberry Pi, Synology NAS, Unraid, and more: see **[docs/INSTALL.md](docs/INSTALL.md)**

### Docker (recommended)

The [Quick Start](#quick-start) uses the published image. With compose, mount your media **before the first start** (no demo content is created by default) and edit `docker-compose.yml`:

```yaml
volumes:
  - /path/to/your/media:/media:ro
environment:
  - SHAREBOX_ADMIN_USER=admin
  - SHAREBOX_ADMIN_PASS=choose-a-strong-password  # optional: random if omitted
  - SHAREBOX_TMDB_API_KEY=your_tmdb_api_key  # optional, for poster grid
```

```bash
docker compose up -d
```

If `SHAREBOX_ADMIN_PASS` is omitted, a random 16-character password is printed in `docker logs` at first start only (and saved in `/data/initial-admin-password`). A password shorter than 8 characters, or one of `changeme`, `sharebox`, `admin`, `password`, stops the container at first start (exit code 1). The host port is `${SHAREBOX_PORT:-8080}`. More options (bind mount for NAS, public demo, ghcr image): [docs/INSTALL.md](docs/INSTALL.md).

<details>
<summary>Environment variables</summary>

| Variable | Default | Description |
|---|---|---|
| `SHAREBOX_ADMIN_USER` | `admin` | Admin panel username |
| `SHAREBOX_ADMIN_PASS` | *(random)* | Admin panel password; if unset, a random one is generated and logged once |
| `SHAREBOX_MEDIA_DIR` | `/media/` | Media path inside the container |
| `SHAREBOX_TMDB_API_KEY` | *(none)* | TMDB API key for poster grid |
| `SHAREBOX_DEMO_DATA` | `false` | Create rich sample media (10s clips, dual audio/subtitles, TMDB posters); only shared if `$MEDIA_DIR/.sharebox-demo` exists |
| `SHAREBOX_PORT` | `8080` | Host port published by `docker-compose.yml` |
| `PUID` / `PGID` | *(unset)* | User and group IDs the app runs as: set them to the owner of your folders (see [On a NAS](#on-a-nas-synology-portainer)) |
| `SHAREBOX_STREAM_MAX_CONCURRENT` | `4` | Max simultaneous ffmpeg processes |
| `SHAREBOX_STREAM_REMUX_MODE` | *(unset = off)* | Remux mode: `off`, `optin` or `on` (see [Remux](#remux)); wins over `SHAREBOX_STREAM_REMUX_ENABLED` |
| `SHAREBOX_STREAM_REMUX_ENABLED` | `false` | Legacy switch: `true` is the same as mode `on` |
| `SHAREBOX_BANDWIDTH_QUOTA_TB` | `100` | Monthly bandwidth quota (TB) |
| `SHAREBOX_TRUSTED_PROXIES` | *(unset)* | Reverse proxy IPs or CIDRs, comma-separated; `X-Forwarded-For` is believed only from them (see [Behind a reverse proxy](#behind-a-reverse-proxy)) |

</details>

### On a NAS (Synology, Portainer)

On a NAS, your folders belong to your NAS user. The app runs as `www-data` (UID 82) unless you set `PUID` and `PGID`. Without them, a media folder closed to other users looks empty, and the data folder ends up owned by UID 82.

Use the IDs of the NAS user who owns your media files: over SSH, `id` shows yours and `ls -ln /volume1/Media` shows the owner of the files (on Synology, enable SSH in **Control Panel > Terminal & SNMP**). The first Synology admin is usually `1026`, and the `users` group is `100`. If they differ or show `0`, use yours from `id`, as long as you can open the media folder in File Station (`0` is ignored). Create an empty data folder first (File Station on Synology), then paste this into **Container Manager > Project > Create**, or into a Portainer **Stack**:

```yaml
services:
  sharebox:
    image: ghcr.io/ohugonnot/sharebox:latest
    container_name: sharebox
    ports:
      - "8080:80"
    volumes:
      - /volume1/docker/sharebox/data:/data   # create this folder first
      - /volume1/Media:/media:ro              # the folder you want to share
    environment:
      - PUID=1026   # owner of your media files (never 0)
      - PGID=100    # their group
    restart: unless-stopped
```

Open `http://<nas-ip>:8080/share/` and log in as `admin`. The password is printed in the container log on the first start (Container Manager: **Container** > sharebox > **Details** > **Log**; Portainer: **Containers** > sharebox > **Logs**). It is also saved on the first start in `/volume1/docker/sharebox/data/initial-admin-password` (`sudo cat` it over SSH). Already started once without `PUID`/`PGID`? Stop it; if it was already in use, run `sudo chown -R 1026:100 /volume1/docker/sharebox/data` (your own IDs); then add them and rebuild (Container Manager: edit the YAML, Save, **Build**; Portainer: **Editor** > **Update the stack**). On Unraid, use the template instead: [docs/INSTALL.md](docs/INSTALL.md#4-unraid).

### One-line installer (Debian/Ubuntu)

```bash
curl -fsSL https://raw.githubusercontent.com/ohugonnot/sharebox/master/install.sh | sudo bash
```

Installs PHP, ffmpeg, configures nginx or Apache, sets up HTTP basic auth.

<details>
<summary>Manual installation</summary>

```bash
git clone https://github.com/ohugonnot/sharebox.git /var/www/sharebox
cd /var/www/sharebox
cp config.example.php config.php    # edit BASE_PATH
mkdir -p data && chown www-data:www-data data
htpasswd -c /etc/sharebox.htpasswd admin
# Copy nginx.conf.example to your nginx config, reload
```

Requires: PHP 8.1+ (`pdo_sqlite`), ffmpeg, nginx or Apache.

</details>

<details>
<summary>Web server configuration</summary>

#### Nginx

Copy `nginx.conf.example` and adapt paths. Key points:
- `/share` is protected by HTTP basic auth
- `/dl/...` is public (no auth)
- `X-Accel-Redirect` serves files efficiently via sendfile
- `data/` is blocked from direct access

#### Apache

The `.htaccess` handles rewriting. Enable `mod_rewrite`, set `AllowOverride All`, and set `XACCEL_PREFIX` to `''` in `config.php` (Apache doesn't support X-Accel-Redirect). On Apache, include-only `.php` files stay directly reachable; nginx or Docker is the supported setup.

For the PDF reader, do not compress `?inline=1` responses: mod_deflate (and mod_proxy_fcgi without `ap_trust_cgilike_cl`) drop `Content-Length`, and pdf.js then downloads the whole file before showing page 1. Inside the `/dl/` block: `<If "%{QUERY_STRING} =~ /(^|&)inline=1(&|$)/">SetEnv no-gzip 1` / `SetEnv ap_trust_cgilike_cl 1</If>`.

</details>

## Behind a reverse proxy

The container speaks plain HTTP on port 80 and serves two paths: `/share/` (admin) and `/dl/` (public links). Proxy the whole host to it.

**Proxy in a container** (the examples below): put both on one user-defined network, so the proxy reaches ShareBox by its name. In the Quick Start command, replace `-p 8080:80` with `--network proxy` (after `docker network create proxy`), and start the proxy on that network too. With compose, declare `proxy` under the top-level `networks:` with `external: true`, list it under the ShareBox service's `networks:`, and drop its `ports:`; an external network keeps its exact name, `proxy`.

**Proxy on the host**: publish the port on the loopback only (`-p 127.0.0.1:8080:80`; with compose, `"127.0.0.1:${SHAREBOX_PORT:-8080}:80"` under `ports:`), point the proxy at `127.0.0.1:8080`, and give the gateway of ShareBox's network to `SHAREBOX_TRUSTED_PROXIES` (below): `docker inspect sharebox -f '{{range .NetworkSettings.Networks}}{{.Gateway}},{{end}}'` prints it (`172.17.0.1,` with a plain `docker run`; under compose, replace `sharebox` with the container name from `docker compose ps`).

**Caddy**

```
media.example.com {
    reverse_proxy sharebox:80
}
```

**Traefik v3** (labels on the `sharebox` service in compose; `websecure` and `letsencrypt` are your own entrypoint and resolver names)

```yaml
labels:
  - traefik.enable=true
  - traefik.http.routers.sharebox.rule=Host(`media.example.com`)
  - traefik.http.routers.sharebox.entrypoints=websecure
  - traefik.http.routers.sharebox.tls.certresolver=letsencrypt
  - traefik.http.services.sharebox.loadbalancer.server.port=80
```

**Nginx Proxy Manager**: forward to `sharebox`, port `80`, scheme `http`, with an SSL certificate and Force SSL on. In the Advanced tab, add `proxy_buffering off;` (downloads and transcodes go straight to the client instead of being spooled to the proxy's disk) and `proxy_read_timeout 3600s;`.

All three send `X-Forwarded-Proto`, which ShareBox uses to mark the session cookie `Secure`. Plain nginx with Let's Encrypt: see [docs/INSTALL.md](docs/INSTALL.md#reverse-proxy--https-nginx--lets-encrypt).

**Set `SHAREBOX_TRUSTED_PROXIES`.** Without it every visitor has the proxy's address, so one person's failed logins lock everybody out. Give it the proxy's IP, or the subnet of the shared Docker network (every container on that network is then trusted). Proxy on the host: give it the gateway found above instead.

```bash
docker network inspect proxy -f '{{range .IPAM.Config}}{{.Subnet}},{{end}}'
# then: -e SHAREBOX_TRUSTED_PROXIES=172.18.0.0/16,
```

Known limit: links sent by email from the admin panel start with `http://`. A proxy that redirects HTTP to HTTPS (Caddy by default, Force SSL in Nginx Proxy Manager) moves the reader to HTTPS on the first click.

## Security

- All database queries use prepared statements (zero SQL injection surface)
- Path traversal prevented via `realpath()` + base path validation
- Bcrypt password hashing with brute-force rate limiting
- CSRF tokens on all POST actions (`hash_equals` comparison)
- Session regeneration after authentication
- Content-Disposition header injection prevention
- Shell commands escaped with `escapeshellarg()` everywhere
- 1,100+ PHPUnit tests including security-specific test cases, plus Docker security checks run on the built image
- PHPStan level 5 static analysis in CI

## Testing

```bash
composer install
vendor/bin/phpunit          # 1,100+ tests
vendor/bin/phpstan analyse  # Level 5
```

CI runs on GitHub Actions across PHP 8.1, 8.2, 8.3, and 8.4.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for release history.

## License

[MIT](LICENSE)
