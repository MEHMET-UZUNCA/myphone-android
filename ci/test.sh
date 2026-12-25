#!/bin/bash
# Started by .github/workflows/android.yml once the emulator is ready
set -x
adb root; adb wait-for-device
adb shell settings put global window_animation_scale 0; adb shell settings put global transition_animation_scale 0; adb shell settings put global animator_duration_scale 0
adb shell 'setprop persist.sys.locale tr-TR; stop; sleep 2; start'; sleep 25; adb wait-for-device
until [ "$(adb shell getprop sys.boot_completed | tr -d '\r')" = 1 ]; do sleep 2; done; sleep 5
adb shell svc power stayon false; adb shell settings put system screen_off_timeout 1800000
adb shell ping -c1 sip.rockshotel.com
adb install -g app/build/outputs/apk/release/*.apk
adb logcat -c; set +x
python3 -u ci/test_app.py; R=$?
adb logcat -d > out/logcat.txt; adb logcat -d -b crash | tail -60
exit $R
