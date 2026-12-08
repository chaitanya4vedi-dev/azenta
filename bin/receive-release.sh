#!/bin/sh
# Forced command for the dedicated GitHub Actions deployment key.
set -eu
umask 027
release=${SSH_ORIGINAL_COMMAND:-}
base="$HOME/azenta"
if [ "$release" = install-firebase ]; then
  shared="$base/shared"
  test -d "$shared" || { echo 'Azenta shared directory is missing'; exit 1; }
  tmp=$(mktemp "$shared/.firebase-service-account.XXXXXX")
  trap 'rm -f "$tmp"' EXIT
  cat > "$tmp"
  php -r '$v=json_decode(file_get_contents($argv[1]),true); if (!is_array($v) || ($v["type"]??"")!=="service_account" || ($v["project_id"]??"")!=="azenta-2c243" || !filter_var($v["client_email"]??"",FILTER_VALIDATE_EMAIL) || !is_string($v["private_key"]??null)) exit(1);' "$tmp" || { echo 'Invalid Firebase service-account document'; exit 1; }
  chmod 600 "$tmp"
  mv -f "$tmp" "$shared/firebase-service-account.json"
  trap - EXIT
  exit 0
fi
case "$release" in r-*) ;; *) exit 64;; esac
printf '%s\n' "$release" | grep -Eq '^r-[0-9]+-[0-9]+$' || exit 64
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


# Release announcements run after activation and are retried by the scheduler.
nohup php "$base/current/bin/workspace-jobs.php" --release-only </dev/null >> "$base/shared/workspace-jobs.log" 2>&1 &
