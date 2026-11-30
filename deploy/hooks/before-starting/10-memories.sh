#!/bin/sh
# Install the Memories build from the image on every start and run any
# pending migrations of the app.
set -e

/usr/local/bin/install-memories

# occ upgrade refuses to run in maintenance mode. Failing here would stop
# the container from starting at all, so leave the upgrade for later.
if php -r 'include "/var/www/html/config/config.php"; exit(empty($CONFIG["maintenance"]) ? 1 : 0);'; then
  echo "Nextcloud is in maintenance mode: skipping occ upgrade for Memories."
  echo "Turn it off and run 'occ upgrade' once the maintenance is done."
  exit 0
fi

php /var/www/html/occ app:enable memories
php /var/www/html/occ upgrade --no-interaction

# Nextcloud versions script URLs by app version, which this fork keeps
# across builds, so browsers and the Memories service worker would keep
# the old JavaScript. The theming cache buster is part of every script
# URL: tie it to this build so a new build gets new URLs.
build=$(cksum /usr/src/memories/js/memories-main.js | cut -d' ' -f1)
if [ "$(php /var/www/html/occ config:app:get theming cachebuster)" != "$build" ]; then
  php /var/www/html/occ config:app:set theming cachebuster --value="$build"
fi
