#!/bin/sh
# Forced command for the dedicated GitHub Actions deployment key.
set -eu
umask 027
release=${SSH_ORIGINAL_COMMAND:-}
case "$release" in r-*) ;; *) exit 64;; esac
printf '%s\n' "$release" | grep -Eq '^r-[0-9]+-[0-9]+$' || exit 64
base="$HOME/azenta"
test -r "$base/shared/config.php" || { echo 'Provision shared/config.php for the Azenta database'; exit 1; }
stage="$base/releases/$release"
mkdir "$stage"
tar --no-same-owner -xzf - -C "$stage"
cd "$stage"
ln -s ../../shared/config.php config.php
php bin/migrate.php
php -r 'require "app/core.php"; query("SELECT id FROM alerts LIMIT 1");'
cd "$base"
ln -s "releases/$release" "current-$release"
mv -Tf "current-$release" current

