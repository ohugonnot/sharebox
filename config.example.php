<?php
/**
 * ShareBox configuration
 * Copy this file to config.php and adjust values for your environment.
 */

// Root directory for file browsing and sharing.
// All shared files must be located under this path.
define('BASE_PATH', '/path/to/your/files/');

// Path to the SQLite database (auto-created on first use).
define('DB_PATH', __DIR__ . '/data/share.db');

// X-Accel-Redirect prefix for nginx (must match the internal location block).
// Set to '' (empty string) if using Apache.
define('XACCEL_PREFIX', '/internal-download');

// Base URL for public download links.
// Must match your web server rewrite rules.
define('DL_BASE_URL', '/dl/');

// Maximum total size allowed for ZIP downloads (in bytes). Default: 10 Go.
define('MAX_ZIP_SIZE', 10 * 1024 * 1024 * 1024);
// Max number of files and folders in one ZIP download (the walk stops there). Default: 50000.
// define('MAX_ZIP_FILES', 50000);

// Monthly bandwidth quota in TB (used by dashboard widget). Requires vnstat.
// The quota section is hidden automatically if vnstat is not installed.
// define('BANDWIDTH_QUOTA_TB', 100);

// Maximum network speed in MB/s (dashboard bar scaling). Default: 125 (1 Gbps).
// Set to 1250 for 10 Gbps, 12 for 100 Mbps, etc.
// define('NET_MAX_MBS', 125);

// rtorrent SCGI socket path. The torrents dashboard section is shown only if
// this socket exists on disk, and then rTorrent is asked before QBITTORRENT_URL. Comment out or set to '' to disable.
// define('RTORRENT_SOCK', '/var/run/rtorrent/<user>.sock');

// TMDB API key for automatic poster fetching in grid view.
// Get a free key at https://www.themoviedb.org/settings/api
// Without this, grid view shows letter placeholders instead of posters.
// define('TMDB_API_KEY', 'your_api_key_here');

// ── FFmpeg encoding (override defaults from functions.php) ──────────────────
// Adjust for your hardware. Defaults are tuned for an 8-core server.
// define('FFMPEG_PRESET', 'veryfast');    // ultrafast|superfast|veryfast|faster|fast|medium|slow
// define('FFMPEG_CRF', 22);              // 18-28 (lower = better quality, more CPU)
// define('FFMPEG_THREADS', 4);           // half your core count recommended
// define('FFMPEG_DECODE_THREADS', 4);    // decoder threads for sources up to 1080p (UHD/HDR stay unbounded)
// define('FFMPEG_FILTER_THREADS', 2);    // filter threads (scale) for sources up to 1080p
// define('FFMPEG_HDR_THREADS', 6);       // tonemapping needs more threads
// define('FFMPEG_TUNE', '');             // '' or 'film'
// define('FFMPEG_BFRAMES', 0);           // 0 = x264 defaults, 2-3 for quality
// define('FFMPEG_REFS', 0);              // 0 = x264 defaults, 3-4 for quality

// ── Hardware transcoding ─────────────────────────────────────────────────────
// ShareBox auto-detects GPU hardware encoders at startup.
// Set manually to force a specific encoder or disable GPU transcoding.
// Options: 'auto' (detect), 'vaapi' (Intel), 'nvenc' (Nvidia), 'v4l2m2m' (Raspberry Pi), 'none' (software only)
// define('FFMPEG_HW_ACCEL', 'auto');
// Intel VAAPI: path to the DRI render node (default /dev/dri/renderD128).
// define('FFMPEG_VAAPI_DEVICE', '/dev/dri/renderD128');

// ── Remux (video copy, audio AAC: almost no CPU, but the source bitrate goes out) ──
// 'off' (default): the server refuses stream=remux. 'optin': only browsers where the viewer set localStorage
// sb_remux=1 (or opened a link with ?remux=1) use it. 'on': default for eligible files (H.264 8-bit, no burnt-in subtitle).
// define('STREAM_REMUX_MODE', 'off');
// Above this source bitrate (kb/s) the player transcodes instead (bandwidth quota). 0 = no ceiling.
// define('STREAM_REMUX_MAX_KBPS', 12000);

// Link back to a host site, shown in the authenticated browser (/dl/home).
// define('BACK_LINK_URL', '/');
// define('BACK_LINK_LABEL', 'Home');
// Also on share links (/dl/<token>), when everyone who gets a link has an account on the host site:
// define('BACK_LINK_ON_SHARES', true);

// Folders hidden from every listing and never served, at any depth below BASE_PATH (names, not paths).
// define('HIDDEN_DIRS', ['_h5ai', 'private-app']);

// ── Seedbox ──────────────────────────────────────────────────────────────────
// Seedbox mode (qBittorrent link, system accounts, password wrapper) turns on by itself when
// /usr/local/bin/seedbox-adduser exists. Set this to force it on (tests, or a host where the scripts
// are installed in /usr/local/bin but the detection fails).
// define('SEEDBOX_MODE', true);

// ── Reader ───────────────────────────────────────────────────────────────────
// EPUB books in the reader (needs foliate-js, not shipped yet). PDF always works.
// define('READER_EPUB_ENABLED', false);
