# Changelog

All notable changes to this project will be documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Security
- **Torrent metadata and users' dotfiles are never served, whatever the link or the account.** On a seedbox every `.torrent` (session folders, watch folders, files dropped next to the data) carries the member's private-tracker passkey, and any user could download other users' copies through browse, public links, folder ZIPs and search. Now refused everywhere (browse, `create`, `/dl/<token>?p=`, ZIP, both searches, `mark_watched`) and hidden from listings: `.torrent` and its client renames (`.torrent.added`…), rtorrent/libtorrent session files, qBittorrent `.fastresume`, dot folders whose name holds `session`, `.rtorrent.rc`, dot entries directly in `BASE_PATH` and at the top of each first-level folder, and `HIDDEN_DIRS` at any depth. Searches leave these out in `find` itself, before counting results (dot entries and `HIDDEN_DIRS` folders are pruned, torrent names excluded), so a watch folder full of torrents or a large hidden folder no longer pushes real results off the page. **Upgrade notes:** this applies to the admin too (an admin can no longer share a `.torrent` or a user's dotfiles); `HIDDEN_DIRS` content is no longer served at all, only hidden as before; a non-admin can no longer create a public link on the whole `BASE_PATH` (403), so box users in their own folder with the `private` flag instead.
- **Apache installs: `.htaccess` denies development files** (dotfiles, `tools/`, `tests/`, `docs/`, `vendor/`, compose and build manifests, `*.md`). The nginx/Docker setup already did.
- **Searches no longer come back empty on a link that sits on a dot folder**: dot entries below the search root are pruned instead of filtering the whole path.
- **Apache: running `install.sh` again closes `/share/` left open by older installers.** Their Apache site file put `Require all granted` next to `Require valid-user`, so the admin panel answered without the browser password. Such a file has no checksum record and passes the configuration test, so it was kept. The installer now reads the file: with a `Require all granted` directly in the `<Directory>` of the install directory (or in a `<RequireAny>` or `<IfModule>` there), edited by hand or not, the new site file takes over and the old one moves to `/var/lib/sharebox/replaced/`. If the web server refuses the new file, the installer stops with an error, leaves the old file in place and the site disabled if it was, and puts the new version in `/var/lib/sharebox/proposed/`; any other stop after the site is enabled also puts a disabled site back. After the reload, `/share/login.php` answering without a password on port 80 is reported in bold, whatever access rule causes it. The new file answers on port 80 only: HTTPS lines added to the old one have to be merged back from that copy.
- **nginx: only the real entry points run as PHP.** `index`, `admin`, `login`, `logout`, `ctrl`, `poster` and six `api/*` scripts are allowed; every other `.php` answers 404. Include-only files (`db.php`, `functions.php`, `config.php`, ...) used to run when requested directly, without a session. The Docker image, `install.sh` and the examples are fixed. **Bare-metal installs:** under `location ^~ /share`, replace the line that opens your `location ~ \.php$ {` block with the allowlist line of `nginx.conf.example` and keep the block's body (your own `fastcgi_pass` socket); right after that block add `location ~ \.php$ { return 404; }`; then `nginx -t && systemctl reload nginx`. A custom config that routes `/dl/home` to `/share/browse.php` must add `browse` to its own list. On Apache, include-only `.php` files stay directly reachable; nginx or Docker is the supported setup.
- **Share links: a link root swapped for a symlink after creation is refused (403).** Only the `BASE_PATH` prefix (or the creator's own folder, for links stored resolved) may be a symlink, or the target lie under `NVME_PATH`; the check ignores PHP's realpath cache, and so do browse, create and mark-watched in the admin panel; before, a private user's folder link replaced by a symlink to another user's folder served that folder anonymously.
- `mark_watched` checks the path against the user's own folder: a private user gets the same 404 for an existing and a missing file outside it.
- **nginx: `/share/auth.php/x.php` no longer runs `auth.php`.** The `.php` location now answers 404 when the requested file does not exist, so a path suffix cannot reach a script past the exact-match denies (`auth.php`, `api/auth_check.php`) and PHP-FPM no longer walks back to the real script. The Docker image, `install.sh` and the examples are fixed; **bare-metal installs must add `if (!-f $request_filename) { return 404; }` as the first line of the PHP block (the allowlist one, see the first entry)**, then `nginx -t && systemctl reload nginx`.
- **ZIP download: the tree walk takes a stream slot first and stops at a limit.** Any holder of a public link could start dozens of walks of a huge tree at once. The walk now waits for one of the `STREAM_MAX_CONCURRENT` slots (503 when none frees up), and stops as soon as the tree passes `MAX_ZIP_SIZE` or the new `MAX_ZIP_FILES` (default 50000), both answering 413.
- A NUL byte in `?p=` (download page) or in a browse, create or mark-watched path answers 403 or 404 instead of a 500.
- **nginx: internal code and dotfiles are no longer served.** In the Docker image the server no longer has a document root, so `/config.php`, `/functions.php` and the other files of `/app` outside `/share` answer 404 instead of being sent as text (they held `TMDB_API_KEY` among others). `/share/(tools|cron|docker|handlers|views|scripts|tests|vendor|docs)/` and any `/.` path (`.git`, `.htaccess`) are denied, and an unknown `/share/...` path answers 404 instead of serving `index.php` source (`try_files ... =404`). The Docker image and `install.sh` are fixed; **existing bare-metal installs must update their nginx config**: inside `location ^~ /share`, above the PHP blocks, add
  ```nginx
  location ~ ^/share/(tools|cron|docker|handlers|views|scripts|tests|vendor|docs)/ { deny all; }
  location ~ /\. { deny all; }
  ```
  and change the last line to `try_files $uri $uri/ =404;`, then `nginx -t && systemctl reload nginx` (full example in `docs/INSTALL.md`). The CLI-only scripts (`tools/tmdb-worker.php`, `tools/tmdb-backfill-rating.php`, `docker/demo-bootstrap.php`) also refuse to run under a web server, and `tools/remux-recette/` is no longer in the Docker image.
- **Docker: `SHAREBOX_TRUSTED_PROXIES`** (comma-separated IPs or CIDRs, empty by default). Set it to your reverse proxy so the login and share-password lockouts are keyed on the real client (`X-Forwarded-For`, believed only from those addresses) instead of locking everybody out through the proxy's address.
- **Docker: `/data/initial-admin-password` is deleted at the next start once the admin password has changed.** The image now cleans stale `hls_cache` directories (every 15 min, older than 2 h) like the bare-metal cron, and ships `zip` (folder ZIP downloads failed without it; `install.sh` installs it too).
- **Seedbox: `www-data` can no longer become root through `sudo htpasswd`.** `scripts/sudoers-sharebox` now allows only `seedbox-adduser`, `seedbox-deluser`, the new `sharebox-setpass` wrapper (password on stdin, fixed `/etc/nginx/.htpasswd`) and the new `sharebox-rtorrent` wrapper (`restart`, `stop` or `is-active` of `rtorrent@<user>.service` for one validated user name; there is no `systemctl` entry, because a `*` in sudoers also matches spaces and would let `systemctl stop rtorrent@x sshd` through). `seedbox-adduser` refuses a line break in the password (it fed `chpasswd` a second `user:password` line) and checks the user name. **Upgrade (as root):** `cp scripts/sharebox-setpass scripts/sharebox-rtorrent scripts/seedbox-adduser scripts/seedbox-deluser /usr/local/bin/ && chmod 755 /usr/local/bin/sharebox-setpass /usr/local/bin/sharebox-rtorrent /usr/local/bin/seedbox-adduser /usr/local/bin/seedbox-deluser && cp scripts/sudoers-sharebox /etc/sudoers.d/sharebox && chmod 440 /etc/sudoers.d/sharebox && visudo -c`, or run `scripts/setup-seedbox.sh` again. The admin panel is updated in the same release to call the wrapper. Users absent from `/etc/nginx/.htpasswd` (the first admin, header-provisioned users) are updated in ShareBox only: `sharebox-setpass` exits with code 70 for them and the admin panel carries on; names that `seedbox-adduser` would refuse (capitals, one letter) never reach the wrapper.
- **Seedbox: a seedbox user can no longer make root `chown` a file for them through the rTorrent socket.** The unit's `ExecStartPost` ran as root (`+`) and `chown`ed `/var/run/rtorrent/<user>.sock`, a directory every seedbox user can write: swapping the socket for a symlink to `/etc/shadow` handed that file to the user. It now runs as the user with `chgrp www-data` (no `+`, no `chown`), and `/var/run/rtorrent` is sticky (`1775`) so one user cannot delete another one's socket. **Upgrade existing users (as root):** `sed -i -e 's|^ExecStartPost=+|ExecStartPost=|' -e 's|chown [^ ]*:www-data |chgrp www-data |' /etc/systemd/system/rtorrent@*.service && systemctl daemon-reload && chmod 1775 /var/run/rtorrent && cp scripts/rtorrent.tmpfiles /etc/tmpfiles.d/rtorrent.conf`, then restart each `rtorrent@<user>` service. Every such user must be in group `www-data` (`id -nG <user>`, otherwise `usermod -aG www-data <user>`), or the unit fails at start.
- **Bare metal: the first-run admin password is no longer written to the web server error log** (readable by group `adm`). It goes to `data/initial-admin-password` (mode 0600), as in Docker, and is deleted once the admin password changes. The log only holds the path. The README now presents Docker as the recommended setup.
- `seedbox-deluser` checks the user name and refuses any account that `seedbox-adduser` did not create (uid >= 1000, group `seedbox`, home under `/home/storage/users`): `sudo seedbox-deluser root` is no longer possible from `www-data`. It is part of the upgrade command above (copy to `/usr/local/bin`). `sharebox-setpass` only changes the password of a user already in `/etc/nginx/.htpasswd`.
- `install.sh` reads its prompts from the terminal (`/dev/tty`): `curl ... | sudo bash` no longer feeds the script to its own questions, and without any terminal it stops with a clear message.
- **Sessions are checked against the users table on every request.** A deleted user is logged out, a demoted admin loses admin rights at once, and a password reset ends that user's other sessions. **Upgrade:** everyone logs in once after updating (older sessions carry no password fingerprint).
- **Session cookie** is HttpOnly, SameSite=Lax, and Secure over HTTPS (also behind a proxy sending `X-Forwarded-Proto: https`). PHP also sends `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin` (share tokens no longer leak in the Referer sent to the poster CDN).
- **CSRF:** admin actions that change state are POST-only, and the poster write endpoints on `/dl/` (`tmdb_set`, `folder_type_set`, `ai_recheck`, `tmdb_reload`, `web_poster_save`) require an `X-Requested-With: sharebox` header, which the built-in pages send. These endpoints read the admin session only, so a trusted auth header can no longer create or sign in an admin on `/dl/`.
- **Access control:** private users can no longer create links outside their own folder, `send_email` only works on your own links (admins: any), the dashboard APIs (`api/*`) are admin-only, and a `..` segment in a path is refused.
- **XSS:** torrent and user names on the admin page and subtitle cue text in the player are escaped.
- **Share links:** new tokens end with a 12-character random suffix (was 4) and the name part is capped at 38 characters. Existing links keep their short suffix: recreate the sensitive ones.
- **ZIP downloads** no longer follow symlinks that leave the shared folder (symlinks to the NVMe tier keep working); folders whose name starts with `-` now zip, empty subfolders are kept, and a folder with nothing to archive returns 404.
- **Download limits apply to streaming:** on a limited file link, the first stream of a session counts as one download and new viewers are refused once the limit is reached; a viewer already counted keeps the player, subtitles and thumbnails. Clients that keep no cookies count every stream request.
- Probe, subtitle and keyframe endpoints only accept media extensions, and every ffmpeg and ffprobe call on a user file now takes `-format_whitelist` (the demuxers of the supported types) and `-protocol_whitelist file`, so a playlist or a DASH manifest renamed `.mp4` can no longer make ffmpeg read other files. Anonymous UHD slot ownership is per session instead of per IP address.
- **Resource limits:** HLS releases its stream slot as soon as ffmpeg dies and refused HLS requests leave no cache folder; on-demand subtitle extraction and seek-bar thumbnails are capped (503 with Retry-After, or no thumbnail, when busy); an unknown subtitle track on a huge file returns 404 without starting a worker.
- **Passwords:** minimum length 8 for new and changed passwords (existing shorter ones keep working); user names can no longer start with `-`.
- Docs: the Apache variant is marked untested, `TRUSTED_AUTH_HEADER` wiring (inside the `auth_basic` location only), the AI scan wrapper warning (no `--dangerously-skip-permissions` as root on folder names you do not control), and short threat-model notes in `SECURITY.md`.

### Added
- **Player: a click on Télécharger stops everything the page was running for the playback**: the stream (remux or transcode) and the background subtitle extraction, which used to read the whole file up to its timeout after the page was left. ▶ starts again at the same position. A stopped extraction is not a failure: subtitles asked later are extracted as usual.
- **More video formats play: `ts`, `m2ts`, `mts`, `mpg`, `mpeg`, `vob`, `wmv`, `flv`, `divx`, `ogm`, `3gp`.** They were refused (no Play button, 415, 404 on probe). The ffmpeg input guard now also names the real demuxers of these extensions (`mpeg` for MPEG-PS, `asf`, `flv`; `mpegts`, `avi`, `ogg` and the `3gp` one were already there), and nothing else: DASH/HLS manifests and playlists named like a video stay refused. The player never starts them natively (the probe says neither MP4 nor Matroska): H.264 in TS or M2TS goes to the remux, the other codecs (MPEG-2, WMV, FLV1, MPEG-4 part 2, Theora) to the transcode. `dir_has_video` counts them too.
- **Unraid template.** `templates/sharebox.xml` (with `ca_profile.xml` and `templates/icon.png`) lets Unraid users add ShareBox from its template URL, with `PUID`/`PGID` 99:100 and the media folder read-only, and prepares the Community Applications listing. `tests/docker/unraid-template.sh` runs in CI: it checks the template against `docker/entrypoint.sh` and the Dockerfile, then starts the image with the template defaults, logs in, shares a file and downloads it. The files are kept out of the Docker image.
- **NAS section in the README.** A compose file for Synology Container Manager or a Portainer stack, with `PUID`/`PGID` set to the owner of the media folder and how to read them (`ls -ln`), and how to fix an install first started without them. Without them the app runs as UID 82: a private media folder looks empty and the data folder ends up owned by UID 82. The Synology guide in `docs/INSTALL.md` gets the same settings and loses the obsolete `version:` line.
- **Link back to a host site.** `BACK_LINK_URL` (and `BACK_LINK_LABEL`, default `Home`) adds a "← label" button to the authenticated browser (`/dl/home`). With `BACK_LINK_ON_SHARES = true` it also shows on share links (`/dl/<token>`: folder listing, video player, reader, audiobook), for installs where everyone who gets a link has an account on the host site. Unset: nothing changes.

### Fixed
- **The admin TMDB scan panel no longer stops before the scan starts, nor misses the last lines.** The worker takes its lock a moment after it is launched (and never does without a TMDB key), so the first poll of the live log could already report the scan as finished. The log is also read after the check of the worker, so lines written just before it exits are shown.
- **Transcoding: a script that ends during the hardware encoder's first wait no longer hangs on ffmpeg.** The shell pid was only recorded after that wait (up to 60 s), so a fatal error or an exit there killed nothing and the shutdown function waited for ffmpeg to finish. It is now recorded right after each `proc_open`, including the software retry.
- **Saving a web image as a poster no longer reports success on a truncated write.** `imagejpeg()` answers true on a write cut short (full disk, size limit), so an empty or partial poster was handed out. The image is now encoded in memory and the request answers 500 `cannot save poster`, with no file left, unless every byte reaches the disk.
- **`tmdb-worker.log` no longer grows forever.** It is written by a shell redirection (`>>`) from the cron job and the admin, so the 5 MB rotation of the other logs never reached it. The worker now rotates it at start (3 copies kept): it copies the log to `.1` and empties it in place, so the running scan keeps writing into `tmdb-worker.log`. When the disk has no room for the copy, the log is emptied anyway. `docs/sharebox.logrotate.example` is a logrotate setup for installs without Docker (see `docs/INSTALL.md`).
- **Admin: the live log of "Scan TMDB" shows the scan.** It always stayed empty: the panel asked for the lines after offset 999999999 (its way of finding the end of the log) and never came back below it. An offset past the end now restarts at 0, which also covers a log rotated since the last read.
- **Docker: the admin's "Scan TMDB" button starts the scan.** It ran `/usr/bin/php`, which the image does not have (PHP is in `/usr/local/bin`), so nothing started. It now finds the PHP binary like the other launchers.
- **Docker: `SHAREBOX_BANDWIDTH_QUOTA_TB` is gone.** The dashboard's monthly quota widget needs `vnstat`, which neither image ships, so the value was checked and written to `config.php` but never shown. A container that still sets it starts as before and ignores it. Installs without Docker keep `BANDWIDTH_QUOTA_TB` in `config.php`.
- **Docker: a media folder of group 100 (`users`) is readable without `PGID`.** The app joins the media folder's group at start, but did nothing when that group id already existed in the image: 100 or 101 in the standard image, 100 or 1000 in the GPU image. On a NAS, where shares belong to group 100, a media folder closed to other users looked empty. The app now joins the existing group.
- **The dashboard lists rTorrent's active torrents.** With only `RTORRENT_SOCK` set, the Downloads and Uploads lists showed up but stayed empty: `api/active_torrents.php` asked qBittorrent only. It now reads rTorrent over its SCGI socket whenever that socket exists, even if an old `QBITTORRENT_URL` is still in `config.php`. qBittorrent is used when there is no socket, or when rTorrent does not answer and `QBITTORRENT_URL` is set (a stopped rTorrent leaves its socket behind). The PHP user must be able to open the socket: group `www-data`, as set by the unit that `scripts/seedbox-adduser` writes.
- **`install.sh` works on a fresh Debian 13, and on a fresh server at all.** It stopped with `No supported PHP version found` on Debian 13 (PHP 8.4 only). On any server without the `apps/` include pattern it wrote bare `location` blocks that nginx refused (`"location" directive is not allowed here`); it now writes a full `server` block and disables the stock default site while nobody uses it (unmodified package file, placeholder page only, no other site enabled); when another site still answers by IP address, it says so. Run again, it replaces the site file it wrote itself, including the broken one an older installer left, and keeps a file edited since. The `apps/` include pattern is also found when `sites-enabled/default` is a symlink, the Debian standard. The admin account of the login page is created with the credentials typed in the installer (it used to be `admin` with a random password, never shown), and the cron jobs are installed. Apache: PHP files were sent as source text and nothing asked for a password; the generated site now runs PHP through PHP-FPM, enforces the HTTP auth and serves `/dl/` links. `docs/INSTALL.md` uses the unversioned `php-*` packages and `/run/php/php-fpm.sock`.
- **Transcoding falls back to software when the GPU encoder fails at start.** With `/dev/dri` present but VAAPI unable to encode, the stream answered 200 with an empty body: the fallback checked for EOF right after starting ffmpeg, before it had failed. The first read now decides.
- **Saving a web image as a poster works in Docker and on fresh installs.** The Docker image had no PHP `gd` extension and wrote posters into the root-owned app folder; `install.sh`, the NVIDIA image and the manual install lacked `curl` and `gd`, so TMDB posters never loaded there. Posters now live next to the database (`/data/posters` in Docker, `data/posters` as before on bare metal), and a failed save returns an error instead of a link to a missing file.
- **A folder link whose ZIP limit is reached no longer looks expired on the home page.** The download limit of a folder link only caps its ZIP; browsing and single files keep working, so its card is no longer greyed out.
- `/share` without a trailing slash redirected to an absolute URL that lost the port, and the `https` scheme behind a TLS proxy. The redirect is now relative (`absolute_redirect off`; bare-metal installs add it inside `location ^~ /share`). The Docker ready line no longer prints a dead URL.
- **Empty video streams with ffmpeg 9.** ffmpeg 9.1 only accepts `-thread_queue_size` on an output, so every transcode, HLS and remux command failed on the input ("Error opening input files") and the player got an empty body (HLS: 504). The option is gone from the input side; the output is unchanged on ffmpeg 7.1 and 8.1. The Docker image now pins `php:8.3-fpm-alpine3.25` (ffmpeg 9.1) instead of the floating tag, and `tests/docker/smoke.sh` checks that every stream kind returns video and sound.
- **Seedbox: the admin panel and `scripts/sudoers-sharebox` now target the `rtorrent@<user>` service** (they pointed at `qbittorrent@<user>`, which does not exist on a seedbox running rTorrent). Install `sharebox-rtorrent` and re-deploy the sudoers file (see the Security entry above).
- **Deleting a user also deletes the share links they created.** The links used to stay valid after the account was gone.
- **Max downloads on a folder link now counts ZIP downloads.** A folder link with `max_downloads=1` used to serve unlimited ZIPs; each ZIP now counts as one download and the next ZIP answers 410 once the limit is used up. Browsing, viewing files and streaming inside the folder are not counted and keep working after the limit. A refused ZIP (too big, empty folder) or a HEAD request does not use a download.
- The admin panel's delete-user dialog says that the user's share links are deleted too.
- **Docker: `SHAREBOX_MEDIA_DIR` without a trailing slash works.** `/media` gave `/mediabob/` for a private user; the entrypoint now adds the slash.

## [5.2.0] - 2026-12-07

### Changed
- **Seedbox scripts default to the user `seedbox`.** They used to default to one specific server's account. Set `SEEDBOX_USER`, `QBITTORRENT_USER` and the paths in `scripts/seedbox/seedbox.conf`; `setup-seedbox.sh` reads `SEEDBOX_USER` from the environment. The Playwright config now targets `http://localhost:8080` unless `SHAREBOX_TEST_URL` is set.
- **Remux (video copy) starts on the keyframe the server announces.** The picture of a remuxed stream can only start on a keyframe; the old player assumed it started at the requested time and showed the previous GOP (2 to 10 s of image error, measured). `keyframe.php` now answers `{prev,next,offsetPrev,ss,...}` for `mode=remux`, the player asks before opening the stream and uses `offsetPrev` as the stream's time origin; the sound is opened where the picture starts. Real cause of the old "remux desync": not non-monotone PTS. Transcoding is unchanged (it starts at the requested time).
- `STREAM_REMUX_MODE` (`off` default, `optin`, `on`) and `STREAM_REMUX_MAX_KBPS` (12000): the server refuses `stream=remux` when `off`; above the bitrate ceiling, 10-bit H.264 or a video starting well after the sound, the player transcodes. Opt-in in a browser: `?remux=1` (or `localStorage sb_remux=1`).
- Remux review fixes: the position stays right while the keyframe is asked (a +10 pressed meanwhile counts), a forward jump in a GOP longer than 13 s finds the next keyframe (or transcodes) instead of going back, no remux on Safari iOS (HLS), the start lookup has a 4 s budget and is skipped in mode `off` (`keyframe.php` answers `disabled`), a failed lookup is not cached, leaving a burnt-in subtitle brings the remux back.
- Remux review fixes, round 2: a passing failure (probe slot busy, 4 s abandon, unknown keyframe, refused start) transcodes that start only: it is not saved as the file's mode nor handed to the next episode, and the next jump tries the remux again (stalls stay lasting); a +10 pressed during a failing keyframe wait is kept; a pause pressed during the wait is kept; a quality chosen while a picture subtitle is burnt in is kept; files whose start lookup always answers nothing (AVI) are cached with a marker instead of being probed at every opening; `KEYFRAME_LOOKUP_TIMEOUT` removed (the 4 s global budget bounds each ffprobe).
- Remux review fixes, round 3: a second passing fallback in a row now keeps the transcode for the page only (reload asks the remux again, nothing saved or handed to the next episode); a picture subtitle burnt during a passing transcode no longer fixes the transcode as the file's mode; the mode button, a pause pressed during a failing keyframe wait, and an old stream resumed during the wait no longer defeat the rule; `{}` from ffprobe is not an answer.
- Subtitle pre-cache review fixes: a pass that ends with a non-zero status (timeout, crash) stores nothing, and neither does the on-demand extraction (no truncated subtitle cached as complete); an undecodable track no longer fails the group (retried track by track, except after a timeout); best-effort I/O (`ionice -c 2 -n 7`) instead of the idle class; a subtitle request during a running pre-cache answers 503 `Retry-After` instead of starting a second full read; the lock is taken at spawn (touched) and the worker uses `find_php_cli()`; at most 2 pre-cache passes at once; only text codecs ffmpeg converts to WebVTT are pre-cached; the preload of the next episode (`noprecache=1`) does not start one.
- Subtitle pre-cache, second review: the player's subtitle retry counters now belong to the track (an endless "Extraction des sous-titres (1/5)" loop and a give-up leaking from one track to the next are gone); the wait for a running pre-cache is a 40 min time budget honouring `Retry-After`, with "Chargement des sous-titres" shown at once (and "long sur un gros fichier" after 30 s); the pre-cache timeout follows the file size (60 s + size at 40 MB/s, 120 to 2400 s); above ~9.4 GB the subtitle request never extracts on demand (it starts the pre-cache and answers 503; a pre-cache that failed is remembered 10 min and answered 500); an extraction that fails is never served as a (truncated) subtitle; per-track retry only after a quick failure; the server waits 3 s instead of 25 for a running pre-cache; cached probes are reclassified on a hit and a track of unknown codec is labelled "(non pris en charge)", never auto-selected.
- `handlers/probe.php` also returns `pixFmt`, `profile`, `startTime`, `bitrate`, `videoDelay`, `videoOffset0`, `videoStart`.

### Added
- **Remux order and cascade** — the player chooses native, then remux, then transcode; a failed start falls to the next method for that start only. "Original (remux)" in the quality menu brings the remux back. Remux stays off unless `STREAM_REMUX_MODE` is `optin` or `on`, so the default behaviour is unchanged.
- **Undeclared B-frame repair** — H.264 MKV whose B-frames are not declared are repaired on the fly (`-strict:v strict` + `setts` bitstream filter) and announce a small start delay. Transcoding refuses files with an inconsistent frame rate (1080i HDTV captures).
- **Subtitle pre-cache** — every text subtitle track is extracted in the background by a single ffmpeg pass (timeout by file size, global slots, never a truncated WebVTT).
- `tools/remux-recette/` — synthetic fixtures and measurement tools for the remux acceptance tests.
- **Multi-arch Docker image** (`linux/amd64`, `linux/arm64`) published to `ghcr.io/ohugonnot/sharebox` by GitHub Actions on `master` (`latest`) and `v*` tags; a smoke test (`tests/docker/smoke.sh`) must pass before publishing.
- Built-in Docker `HEALTHCHECK`; `GET /` now redirects (302) to `/share/`.
- `PUID` / `PGID` (optional) and `SHAREBOX_PORT` (host port, default `8080`) in the Docker setup.
- **PDF reader** — `?read=1` on a folder (or `?play=1` on a book) opens a full-screen reader with the folder's books; files are served by `?inline=1` (short type list: pdf, epub, jpg, png, webp, gif; anything else 404), with Range and `Cache-Control: no-transform`. Reading position is kept in `localStorage`.
- **Audiobook / album player** — `?listen=1` on a folder plays its tracks in natural order with the folder cover; `.m4b` is now streamed as `audio/mp4`.
- **Folder detection** — `media_kinds.php` tells audiobook and library folders apart from the names already listed (no extra I/O); a folder with any video keeps the video player. Listing gets « Lire » buttons on books and an « Écouter » / « Bibliothèque » shortcut in the toolbar.
- Both pages send their own `Content-Security-Policy` (no inline script); the rest of the app is unchanged.
- `READER_EPUB_ENABLED` (default `false`) in `config.php`: EPUB stays off until foliate-js is shipped.
- Reader and player code is copied from the portal by `tools/sync-reader.sh` (checksums in `reader/UPSTREAM.txt`).

### Security
- The Docker image no longer displays PHP errors to visitors (`display_errors` off); they are written to `docker logs`.
- **Login attempts are limited atomically in the database** — the counter is incremented before the password is checked (5 attempts per client IP / 15 min, IPv6 grouped by /64), so parallel requests can no longer all get through; a locked login answers HTTP 429, it is no longer a per-IP temp file, and it fails closed if the database is unavailable.
- **Share-link password attempts are limited server-side** — the counter is now kept per token and client IP (IPv6 per /64) in the database, so dropping the session cookie no longer resets it. Reported by @marron22.
- **Demo data is opt-in** — `SHAREBOX_DEMO_DATA` is `false` by default, and demo media is only auto-shared if the marker file `$MEDIA_DIR/.sharebox-demo` exists, so real media is never shared by the demo.
- **No more default admin password in Docker** — if `SHAREBOX_ADMIN_PASS` is unset, a random 16-hex password is generated and printed once in `docker logs` at first start. `changeme`, `sharebox`, `admin`, `password`, or a password under 8 characters stops the container (exit 1) at first start; later starts only warn.

- **Stale demo link removed** — when `SHAREBOX_DEMO_DATA` is not `true`, the entrypoint deletes the `/dl/browse` link named `ShareBox Demo` at start, so an install created with the old `DEMO_DATA=true` default no longer keeps its real media public.
- **Initial admin password saved** — a generated password is also written to `/data/initial-admin-password` (root, mode 0600), since the log line is lost when the container is recreated. Never written when `SHAREBOX_ADMIN_PASS` is set.
- **Existing demo media** — a `/media` generated by an older image (no marker) gets `.sharebox-demo` automatically when its content is exactly the demo set; any other content is never marked.
- `PUID` / `PGID` set to `0` are refused like any invalid value.
- **Docker defaults** — `docker-compose.yml` no longer sets `SHAREBOX_ADMIN_PASS=changeme` and `SHAREBOX_DEMO_DATA=true`, and publishes `${SHAREBOX_PORT:-8080}`.
  - Migration for existing installs: the admin password is kept in the `/data` volume and is not changed by this update. If your compose file or environment still sets a weak password (`changeme`, `sharebox`, `admin`, `password`, under 8 characters), the container only warns on restart; set a strong `SHAREBOX_ADMIN_PASS` anyway. If you relied on the demo, set `SHAREBOX_DEMO_DATA=true` explicitly and use an empty media folder. Existing links to real media are unaffected.
- A `HEAD` request on a download no longer reads the file: same headers as `GET` (Content-Length, Content-Range, Accept-Ranges), no body. This also covers the native audio/video stream (`?stream=1`, `handlers/stream_native.php`), which goes through the same `serve_file()`.
- A link to a single file with a `max_downloads` limit gets no reader: `?inline=1` and `?play=1` on it stay a plain counted download (attachment, 410 at the limit). Unlimited file links and folder links keep the reader, and reading is not counted.

### Known limitations
- A broken symlink named like a book (`x.pdf`) still counts in the listing's « Bibliothèque · N livres »: checking each entry would add one `is_file` per row to the listing. A `max_downloads=0` file link gets no reader and stays a plain download (the safe side).

## [5.1.0] - 2026-06-20

### Security
- **Fixed PHP injection in the Docker entrypoint** — `SHAREBOX_STREAM_MAX_CONCURRENT`, `SHAREBOX_BANDWIDTH_QUOTA_TB` and `SHAREBOX_STREAM_REMUX_ENABLED` were interpolated raw into `config.php`; now strictly validated (integer / `true|false`) before use.
- **TMDB write endpoints now require admin** — `tmdb_set`, `folder_type_set`, `web_poster_save`, `ai_recheck`, `tmdb_reload`, `tmdb_search`, `web_search` are gated behind `is_admin()` on the public `/dl/{token}` path; `?posters` (grid display) stays public.

### Changed
- **SQLite backup moved out of the request hot path** — `get_db()` no longer triggers a full DB copy on web requests; backup now runs from a dedicated hourly cron (`cron/backup_db.php`).
- ZIP folder download is now bounded by a concurrency slot + `timeout` (DoS hardening).
- Lockfiles (`composer.lock`, `package-lock.json`) are committed; `composer.json` declares the runtime contract (`php >=8.1`, `ext-pdo_sqlite/curl/gd/mbstring/posix`) + MIT license; CI installs those extensions and uses `npm ci`.
- PHPStan now also analyses `download.php`, `admin.php`, `auth.php` and `handlers/` (pre-existing findings baselined; new regressions fail CI).

### Fixed
- `ctrl.php` emitted a `session_start()` Notice that corrupted JSON API responses.
- Docker restart could leave `share.db-wal`/`-shm` owned by root (php-fpm runs as www-data).
- Keyboard focus is visible again (`:focus-visible`) — `outline:none` was set everywhere with no focus-visible style.

### Tests
- **441 tests / 886 assertions** (was 416/824). Converted key paths from source-grep to real execution: `serve_file()` Range handling (206/Content-Range/416), the ffmpeg arg builders, the `probe_cache` readers; e2e for the TMDB admin gate and share-link lifecycle (404 / password / `max_downloads` 410).

## [5.0.0] - 2026-05-25

### Added
- **GPU hardware transcoding** — auto-detected, zero configuration
  - Intel VAAPI (NAS, mini-PC, Synology)
  - NVIDIA NVENC (desktop/laptop GPU via Docker)
  - Raspberry Pi V4L2M2M
  - Graceful fallback: if GPU fails, retries in software automatically
- **Continue Watching** — horizontal "Reprendre" row on browse page, shows last 8 videos with progress bars (localStorage-based)
- **Toast notifications** — inline toasts replace all browser `alert()` dialogs
- **Loading spinner** on file browser during navigation
- **E2E test suite** — 52 Playwright tests covering browse, posters, admin, player, ZIP, search, security
- **GitHub Actions E2E workflow** — Playwright tests run on every push/PR against Docker demo
- **Installation guides** — `docs/INSTALL.md` for Docker, Raspberry Pi, Synology, Unraid, bare metal
- **GPU documentation** — `docs/GPU.md` with setup guides for NVIDIA/Intel/Pi
- **NVIDIA Docker** — `Dockerfile.nvidia` + `docker-compose.nvidia.yml` for plug-and-play GPU testing
- Docker demo ships with `SHAREBOX_DEMO_DATA=true` by default (zero-config first launch)

### Fixed
- **Security (9 fixes):**
  - `ctrl.php`: path oracle via `mark_watched` — validate within BASE_PATH
  - `ctrl.php`: IDOR — non-admin can no longer delete system links
  - `admin.php`: `tmdb_scan_log` added to admin-only actions
  - `download.php`: atomic `max_downloads` check (race condition eliminated)
  - `stream_remux.php`: `escapeshellarg` on audio filter constant
  - `app.js`: XSS via `data.error` and search query — proper HTML escaping
  - `db.php`: default user role changed from 'admin' to 'user' (migration v20)
  - `header.php`: `htmlspecialchars` on `HTTP_HOST` (host header injection)
  - `docker/entrypoint.sh`: sanitize env vars before PHP config injection
- **Auth:** rate-limit file locking (flock) eliminates TOCTOU race condition
- **Streaming:** `CURLOPT_HEADER` set before `curl_exec` — TMDB Retry-After now works
- **Streaming:** HLS key hash includes `filemtime` (synced with handler)
- **Player:** seek while paused no longer restarts the stream
- **Player:** subtitle `_emptyRetries` reset on track switch
- **Player:** subtitle Blob URL revoked on destroy (memory leak fix)
- **Player:** native video confirm timeout 2s→4s (fewer false transcode cascades on slow networks)
- **Dashboard:** torrent poll interval uses correct open/closed accordion state
- **Dashboard:** null-safe pill updates (no crash if DOM element missing)
- **App:** `resp.ok` check before `.json()` on all fetch calls
- **CSS:** `--text-muted` contrast improved to WCAG AA (4.6:1)
- **CSS:** stray `CSS;` token removed from player.css

### Changed
- README: expanded comparison table (vs Plex, Jellyfin, Emby)
- README: SEO keywords for Google discoverability
- GitHub topics: +raspberry-pi, +nas, +emby-alternative, +homelab
- Demo link points to Films grid (12 posters visible immediately)

## [2.0.0] - 2026-03-18

### Added
- System monitoring dashboard in the admin panel
  - 4 metric cards: CPU (%), RAM, Disk (usage + I/O busy%), Network (MB/s)
  - Color-coded status pills visible even when accordion is collapsed
  - 7-day bandwidth history chart (Chart.js, gradient area fills, dark tooltips)
  - Active torrent list via rtorrent SCGI XML-RPC (≥ 50 KB/s filter, sorted by speed)
  - CPU & HDD temperature monitoring (coretemp + drivetemp kernel modules)
  - Adaptive polling: 10 s when expanded, 60 s pill-only when collapsed
  - Accordion and graph state persisted in `localStorage`
- `net_speed` SQLite table — 1-min cron samples, 7-day rolling purge
- 25 new PHPUnit tests (69 total): dashboard helpers, speed API, torrent SCGI parser
- CI matrix: PHP 8.1 / 8.2 / 8.3 tested in parallel
- PHPStan static analysis at level 5 in CI

## [1.9.3] - 2026-02-XX

### Added
- Player UX: overlay pause/play button, fullscreen cursor, stream mode badge (NATIF/REMUX/TRANSCODE)
- Clickable mode badge to force stream mode manually

## [1.9.2] - 2026-02-XX

### Fixed
- Stall watchdog: exponential backoff capped at 2 min (base × 2^n)

## [1.9.1] - 2026-02-XX

### Fixed
- Stall watchdog: differentiated base timeout per mode (remux 10 s, transcode 20 s, burn-in 30 s)

## [1.9.0] - 2026-02-XX

### Added
- Probe-first stream selection: ffprobe before playback, H.264 → remux (zero re-encode), HEVC/AV1 → transcode
- `chooseModeFromProbe()` with `isMP4` detection; probe cache entries without `isMP4` auto-invalidated

## [1.8.0] - 2026-01-XX

### Added
- Keyboard shortcuts: Space/K play-pause, ←/→ ±10 s, F fullscreen, M mute
- Volume slider with orange fill; volume, mute, and playback speed persisted in `localStorage`
- Seekbar hover tooltip with timecode preview
- rAF throttle on `timeupdate` — all seek-bar DOM writes via `requestAnimationFrame`
- Resync button: one-click A/V resync at current position

## [1.7.0] - 2026-01-XX

### Added
- Fullscreen overlay controls with auto-hide timer
- Tap gestures on mobile (tap to show/hide controls)
- Compact player bar below the video

## [1.6.0] - 2026-01-XX

### Added
- Subtitle track selection: text subtitles extracted to WebVTT (JS overlay), image subtitles burned in
- Binary search cue lookup (O(log n) on seek, O(1) amortized forward)
- Stream reliability improvements (stall watchdog, confirmed-mode state machine)

## [1.5.0] - 2025-12-XX

### Added
- ffprobe results cached in SQLite `probe_cache` table (path + mtime key)
- vmtouch page-cache warming for files < 2 GB
- Resync button (reloads stream at current position)
- A/V sync hardening: `aresample async=3000`, `-g 50`, `-thread_queue_size 512`

## [1.4.0] - 2025-12-XX

### Fixed
- iOS streaming: `Accept-Ranges`, `playsinline`, tap-to-play, probe timeout, race condition on load

## [1.3.0] - 2025-12-XX

### Added
- PGS/VOBSUB burn-in via `filter_complex` with `scale2ref` for correct positioning on anamorphic sources
- Adaptive quality levels: 480p, 720p, 1080p

## [1.2.0] - 2025-12-XX

### Added
- CSRF token protection on all admin POST actions
- Path traversal hardening with `realpath()` validation against `BASE_PATH`
- Mail header injection sanitisation
- ZIP download size cap (`MAX_ZIP_SIZE`)
- `session_regenerate_id(true)` after password authentication

## [1.1.0] - 2025-11-XX

### Added
- PHPUnit test suite: security, slug generation, file utilities, concurrency (44 tests)
- GitHub Actions CI with dynamic badge

## [1.0.0] - 2025-11-XX

### Added
- File and folder sharing with human-readable slug URLs
- Password protection (bcrypt) and link expiration
- Built-in video player with ffmpeg transcoding (remux H.264, transcode HEVC/AV1)
- Audio track selection, seek support
- QR code generation (pure JS)
- Email sharing
- ZIP folder download
- Dark theme admin panel
- nginx X-Accel-Redirect support
- SQLite database (auto-created)
