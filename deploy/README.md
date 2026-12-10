# Deployment: familie.nemo.info

Nextcloud 34 with this Memories fork built in, plus Postgres, Redis, the
Nextcloud cron and an rclone SFTP server. Traefik on the server handles
HTTPS (Let's Encrypt).

## Deploy

```bash
deploy/deploy.sh            # origin/master
deploy/deploy.sh my-branch  # a pushed branch, tag or commit
```

The script logs in to `netcup2026`, checks out the ref in
`/opt/familycloud/src`, builds the image there and restarts the containers.
The build (`deploy/Dockerfile`) runs `npm ci`, the external patches and the
production webpack build, and fetches exiftool and go-vod like
`scripts/bundle.sh`. On every start the app container copies the app into
`custom_apps/memories` and runs `occ upgrade`, so migrations run on their own.

The app in the image carries an empty `.git` folder. Nextcloud never updates
apps with a `.git` folder from the App Store, so neither a Nextcloud upgrade
nor the "Update" button in the app settings replaces the fork with upstream
Memories. For the same reason the app is also copied in the `pre-upgrade`
hook, before a new Nextcloud version updates its apps.

## Upgrading from the 8.x fork to the v11 port

The v11 port (branch `port/upstream-v11`) runs upstream's database
migrations (Version900001 to Version900008), which cannot be undone, so try it
on a copy of the data first. The fork's own migrations were renumbered to
`Version1101400…` (xmpfaces) and `Version1101401…` (genealogy); they run again
once but only create tables that are missing, so existing data is untouched.

After the upgrade, existing previews of RAW/AVIF files and the new VIPS
previews may need "Refresh metadata" or `occ memories:index --force`; see
upstream's CHANGELOG for v9 to v11.

## Moving from the old server

`deploy/migrate-from-old-server.sh` copies database and files from the old
server once (see the comments in the script; `REHEARSAL=1` for a test run
that leaves the old server alone).

## Layout on the server

```
/opt/familycloud/
  .env                  # secrets, not in git (see below)
  rclone/rclone.conf    # WebDAV login for the SFTP bridge, not in git
  src/                  # clone of this repo, managed by deploy.sh
/opt/traefik/           # reverse proxy for all sites on the server
```

`.env` holds `NC_DOMAIN`, `POSTGRES_DB`, `POSTGRES_USER`,
`POSTGRES_PASSWORD`, `SFTP_USER`, `SFTP_PASS` and `TZ`.

Handy commands on the server:

```bash
cd /opt/familycloud/src
docker compose -f deploy/compose.yaml --env-file ../.env exec -u www-data app php occ status
docker compose -f deploy/compose.yaml --env-file ../.env logs -f app
```
