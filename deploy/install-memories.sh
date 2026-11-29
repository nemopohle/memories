#!/bin/sh
# Copy the Memories build from the image into custom_apps.
# Called from the entrypoint hooks, runs as www-data.
set -e

target=/var/www/html/custom_apps/memories

rm -rf "$target.new"
cp -a /usr/src/memories "$target.new"
rm -rf "$target"
mv "$target.new" "$target"
