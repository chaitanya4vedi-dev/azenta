#!/usr/bin/env bash
set -eu
app=in.ashki.azenta.debug
adb install -r android/build/outputs/apk/debug/*-debug.apk
adb shell pm grant "$app" android.permission.POST_NOTIFICATIONS
adb shell am start -W -n "$app/in.ashki.azenta.WorkspaceActivity"
for attempt in $(seq 1 15); do
  adb shell uiautomator dump /sdcard/azenta-window.xml >/dev/null
  tree=$(adb shell cat /sdcard/azenta-window.xml)
  if [[ "$tree" == *android.widget.EditText* && "$tree" == *'text="Sign in"'* && "$tree" != *android.webkit.WebView* ]]; then
    exit 0
  fi
  sleep 2
done
adb logcat -d -s AndroidRuntime:E
exit 1
