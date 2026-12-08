# Security Policy

## Reporting a vulnerability

Please report security issues privately, not in a public issue.

- Preferred: use GitHub's "Report a vulnerability" button in the repository's Security tab (private vulnerability reporting).
- If that is not available, open an issue that says you have a security report and asks for a private contact. Do not put details in the issue.

## Supported versions

Only the current `master` branch is supported.

## Threat model notes

- Run ShareBox behind your own HTTPS reverse proxy. Admin sessions and share passwords travel in clear text otherwise.
- The admin is trusted: an admin can create links to any path under `BASE_PATH` and run the TMDB/AI scan. Regular users and link holders are not.
- Docker: the client address used for login and share-password lockouts is the connecting peer. Set `SHAREBOX_TRUSTED_PROXIES` to your proxy address, and only then is `X-Forwarded-For` believed.
- Optional AI scan wrapper: never run `claude --dangerously-skip-permissions` as root on content you do not control (folder and file names come from shares and uploads). Run it as an unprivileged user with a read-only view of the media.
- Seedbox mode: `scripts/sudoers-sharebox` lets `www-data` run three fixed scripts and `systemctl restart|stop|is-active qbittorrent@*` as root. Re-deploy it, and install `sharebox-setpass`, after upgrading (see the changelog).
- The Apache variant of the installer is untested (see `docs/INSTALL.md`).
