#!/usr/bin/env bash
# Proves a signed build updates itself: builds 0.0.1 and 0.0.2, serves 0.0.2 locally,
# launches 0.0.1 and waits for it to download and install the update on quit.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

for name in YAK_SIGNING_IDENTITY YAK_DESKTOP_BUNDLE_ID YAK_QUICK_BUNDLE_ID YAK_TEAM_ID; do
    if [ -z "${!name:-}" ]; then
        echo "refusing to run: $name is not set" >&2
        exit 1
    fi
done

if lsof -nP -iTCP:8765 -sTCP:LISTEN >/dev/null 2>&1; then
    echo "refusing to run: port 8765 is already in use" >&2
    exit 1
fi

export YAK_UPDATE_URL="http://127.0.0.1:8765"
work="$(mktemp -d "${TMPDIR:-/tmp}/yak-prove-update.XXXXXX")"
serverPid=""
appPid=""
hadOffered="untouched"
cleanup() {
    [ -n "$serverPid" ] && kill "$serverPid" 2>/dev/null
    [ -n "$appPid" ] && kill "$appPid" 2>/dev/null
    # Squirrel installs on quit and does not relaunch the app (only quitAndInstall does), yet a late
    # Yak Quick or a relaunched copy can still run from the temporary folder and outlive the first app: stop everything that runs from there until
    # nothing is left, so no late Yak Quick registers a login item after the default is reset.
    for _ in $(seq 1 20); do
        leftover=$(pgrep -f "$work/" 2>/dev/null)
        [ -z "$leftover" ] && break
        for leftoverPid in $leftover; do kill "$leftoverPid" 2>/dev/null; done
        sleep 1
    done
    # Put the default back as it was.
    if [ "$hadOffered" = "" ]; then defaults delete "$YAK_QUICK_BUNDLE_ID" loginItemOffered 2>/dev/null; fi
    return 0
}
trap cleanup EXIT
fail() { echo "FAILED at: $1"; exit 1; }

./scripts/build-quick.sh || fail "build Yak Quick"
for version in 0.0.1 0.0.2; do
    rm -rf release
    npm run build >/dev/null || fail "build $version"
    npx electron-builder --config electron-builder.config.cjs --mac --arm64 -c.extraMetadata.version="$version" >"$work/builder-$version.log" 2>&1 || fail "package $version"
    mkdir -p "$work/$version"
    cp -R release/mac-arm64 "$work/$version/mac" 2>/dev/null || cp -R release/mac "$work/$version/mac"
    if [ "$version" = "0.0.2" ]; then
        mkdir -p "$work/feed"
        cp release/*.zip release/latest-mac.yml "$work/feed/"
    fi
done

installed="$work/installed"
mkdir -p "$installed"
cp -R "$work/0.0.1/mac/Yak.app" "$installed/Yak.app"
plist="$installed/Yak.app/Contents/Info.plist"
[ "$(/usr/libexec/PlistBuddy -c 'Print CFBundleShortVersionString' "$plist")" = "0.0.1" ] || fail "the installed copy does not read 0.0.1"

(cd "$work/feed" && exec python3 -m http.server 8765 --bind 127.0.0.1 >/dev/null 2>&1) &
serverPid=$!
sleep 1

updateLog="$work/update.log"
: > "$updateLog"
# A scratch copy never registers a login item: Yak Quick registers one only when it was not offered before.
hadOffered=$(defaults read "$YAK_QUICK_BUNDLE_ID" loginItemOffered 2>/dev/null || echo "")
defaults write "$YAK_QUICK_BUNDLE_ID" loginItemOffered -bool true
YAK_UPDATE_LOG="$updateLog" "$installed/Yak.app/Contents/MacOS/Yak" &
appPid=$!

waited=0
until grep -q "update-downloaded 0.0.2" "$updateLog"; do
    sleep 2; waited=$((waited + 2))
    [ "$waited" -ge 300 ] && fail "waiting for update-downloaded (5 minutes)"
done

# Squirrel needs a moment after the download to stage the install; a person never quits within milliseconds of it.
sleep 15
osascript -e "quit app id \"$YAK_DESKTOP_BUNDLE_ID\"" || fail "quit the app"

waited=0
until [ "$(/usr/libexec/PlistBuddy -c 'Print CFBundleShortVersionString' "$plist")" = "0.0.2" ]; do
    sleep 2; waited=$((waited + 2))
    [ "$waited" -ge 120 ] && fail "waiting for the installed version to read 0.0.2 (2 minutes)"
done

echo "PROVEN: 0.0.1 updated itself to 0.0.2"
codesign --verify --deep --strict "$installed/Yak.app" && echo "codesign: valid" || echo "codesign: FAILED"
echo "spctl: $(spctl --assess --type execute -vv "$installed/Yak.app" 2>&1 | tr '\n' ' ')"
