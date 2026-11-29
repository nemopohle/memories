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
