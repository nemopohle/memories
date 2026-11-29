#!/bin/sh
# Install the Memories build from the image on every start and run any
# pending migrations of the app.
set -e

/usr/local/bin/install-memories

php /var/www/html/occ app:enable memories
php /var/www/html/occ upgrade --no-interaction
