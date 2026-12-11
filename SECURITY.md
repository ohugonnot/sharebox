# Security Policy

## Reporting a vulnerability

Please report security issues privately, not in a public issue.

- Preferred: use GitHub's "Report a vulnerability" button in the repository's Security tab (private vulnerability reporting).
- If that is not available, open an issue that says you have a security report and asks for a private contact. Do not put details in the issue.

## Supported versions

Only the current `master` branch is supported.

## Threat model notes

- Run ShareBox behind your own HTTPS reverse proxy. Admin sessions and share passwords travel in clear text otherwise.
- The admin is trusted: an admin can create links to any path under `BASE_PATH` (except torrent metadata, users' dotfiles and `HIDDEN_DIRS`, never served to anyone) and run the TMDB/AI scan. Regular users and link holders are not.
- Docker: the client address used for login and share-password lockouts is the connecting peer. Set `SHAREBOX_TRUSTED_PROXIES` to your proxy address, and only then is `X-Forwarded-For` believed.
- Optional AI scan wrapper: folder and file names come from shares, uploads and torrents, so they can carry prompt-injection instructions. With `--dangerously-skip-permissions` every such instruction runs as the account that launches the scan, whatever that account is (not only root). Do not let the web server launch it unattended (no sudo rule for `www-data`). Run `/tmdb-scan` by hand in an interactive Claude Code session, where each command is shown before it runs, or in a throw-away account that has no sudo, no SSH key, no write access outside a scratch folder and no secrets in reach.
- Seedbox mode: `scripts/sudoers-sharebox` lets `www-data` run four fixed scripts as root (`seedbox-adduser`, `seedbox-deluser`, `sharebox-setpass`, and `sharebox-rtorrent`, which only restarts, stops or queries `rtorrent@<user>.service` for a validated user name) and no `systemctl` entry. Re-deploy it, and install `sharebox-setpass` and `sharebox-rtorrent`, after upgrading (see the changelog).
- Seedbox accounts are not isolated from ShareBox or from each other: every seedbox account is in group `www-data`, so it can read ShareBox's data (password hashes, link tokens) and drive other users' rTorrent. Give seedbox accounts only to people you trust.
- The Apache variant of the installer is untested (see `docs/INSTALL.md`). On Apache, include-only `.php` files stay directly reachable; nginx or Docker is the supported setup.
