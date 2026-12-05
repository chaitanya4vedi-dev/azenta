#!/usr/bin/env bash
set -eu
app=${1:-in.ashki.azenta.debug}
if [[ $# -gt 1 ]]; then
  adb install -r "$2"
else
  adb install -r android/build/outputs/apk/debug/*-debug.apk
fi
adb shell pm grant "$app" android.permission.POST_NOTIFICATIONS
adb shell am start -W -n "$app/in.ashki.azenta.WorkspaceActivity"
for attempt in $(seq 1 15); do
  adb shell uiautomator dump /sdcard/azenta-window.xml >/dev/null
  tree=$(adb shell cat /sdcard/azenta-window.xml)
  if [[ "$tree" == *android.widget.EditText* && "$tree" == *'text="Sign in"'* && "$tree" != *android.webkit.WebView* ]]; then
    mkdir -p android-smoke
    adb exec-out screencap -p > "android-smoke/$app.png"
    exit 0
  fi
  sleep 2
done
adb logcat -d -s AndroidRuntime:E
exit 1
