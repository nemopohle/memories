#!/bin/sh
# Runs before Nextcloud upgrades itself (new image version). Installing the
# fork first matters: the upgrade also updates apps from the App Store, and
# only the fork's .git marker stops it from replacing Memories.
exec /usr/local/bin/install-memories
