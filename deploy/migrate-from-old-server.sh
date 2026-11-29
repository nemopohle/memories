#!/usr/bin/env bash
# One-time move of familie.nemo.info from the old server (netcup-neu,
# /opt/familycloud) to this server. Run on the new server with an SSH agent
# that can log in to the old one:
#
#   ssh -A netcup2026 /opt/familycloud/src/deploy/migrate-from-old-server.sh
#
# Puts the old instance into maintenance mode, copies the database and the
# Nextcloud volume, then starts everything here. Switch DNS afterwards.
#
# REHEARSAL=1 copies without touching the old instance and starts only the
# app here (no cron, no SFTP), to test the new setup before the real move.
set -euo pipefail

OLD="${OLD:-root@v220240437011265255.hotsrv.de}"
REHEARSAL="${REHEARSAL:-0}"
VOL=/var/lib/docker/volumes/familycloud_nextcloud_data/_data

cd /opt/familycloud/src
. ../.env
C="docker compose -f deploy/compose.yaml --env-file ../.env"

if [ "$REHEARSAL" != 1 ]; then
  echo "== Old server: maintenance mode on, cron and SFTP off"
  ssh "$OLD" "cd /opt/familycloud && docker compose exec -T -u www-data app php occ maintenance:mode --on && docker compose stop cron sftp"
fi

echo "== Stop app here, keep database running"
$C stop app cron sftp 2>/dev/null || true
$C up -d db redis
sleep 5

echo "== Copy database"
ssh "$OLD" "cd /opt/familycloud && docker compose exec -T db pg_dumpall -U $POSTGRES_USER --clean --if-exists" \
  | $C exec -T db psql -q -U "$POSTGRES_USER" -d postgres 2>&1 \
  | grep -vE "current user cannot be dropped|does not exist, skipping|already exists|set_config|^-+$|^\s*$|^\(1 row\)$" || true

echo "== Copy files"
find "$VOL" -mindepth 1 -delete
ssh "$OLD" "tar -C /var/lib/docker/volumes/familycloud_nextcloud_data/_data --numeric-owner -cf - ." \
  | tar -C "$VOL" --numeric-owner -xpf -

# config.php comes from the old instance, which is in maintenance mode now.
# Start here without it, or the upgrade on first start cannot finish.
sed -i "s/'maintenance' => true,/'maintenance' => false,/" "$VOL/config/config.php"

if [ "$REHEARSAL" = 1 ]; then
  echo "== Start app only (rehearsal)"
  $C up -d --no-deps --force-recreate app
else
  echo "== Start everything"
  $C up -d --remove-orphans --force-recreate
fi

echo "== Wait for the app to finish starting"
for _ in $(seq 60); do
  $C logs app 2>&1 | grep -q "Command line: 'apache2 -D FOREGROUND'" && break
  sleep 5
done
$C exec -T -u www-data app php occ maintenance:mode --off
$C exec -T -u www-data app php occ db:add-missing-indices
$C exec -T -u www-data app php occ status
$C exec -T -u www-data app php occ app:list | grep -E "^\s+- memories:"

# The old instance stays in maintenance mode: until DNS has switched,
# visitors there see the maintenance page and cannot write anything.

echo "Done. Now point familie.nemo.info to $(hostname -I | cut -d' ' -f1)."
