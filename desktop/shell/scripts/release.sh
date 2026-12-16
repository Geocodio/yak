#!/usr/bin/env bash
# Builds the signed Yak.app and its dmg and zip into desktop/shell/release/. The same steps run in
# CI and on a Mac. Needs YAK_TEAM_ID, YAK_QUICK_BUNDLE_ID, YAK_DESKTOP_BUNDLE_ID, YAK_SIGNING_IDENTITY
# and YAK_UPDATE_URL. Notarization runs when APPLE_API_KEY (a path), APPLE_API_KEY_ID and
# APPLE_API_ISSUER are set, and is skipped otherwise. The signed dmg is notarized once: its ticket
# covers the app inside it, and the app is stapled from that ticket.
set -euo pipefail
cd "$(dirname "$0")/.."

for name in YAK_TEAM_ID YAK_QUICK_BUNDLE_ID YAK_DESKTOP_BUNDLE_ID YAK_SIGNING_IDENTITY YAK_UPDATE_URL; do
    if [ -z "${!name:-}" ]; then
        echo "refusing to release: $name is not set" >&2
        exit 1
    fi
done

YAK_VERSION="$(node -p "require('./package.json').version")"
export YAK_VERSION

scripts/write-quick-config.sh
scripts/build-quick.sh
npm run build
rm -rf release
builder=(npx electron-builder --config electron-builder.config.cjs --arm64 --publish never)
app=release/mac-arm64/Yak.app
dmg="release/Yak-$YAK_VERSION-arm64.dmg"

# 1. The signed app. 2. The dmg from that exact app (--prepackaged neither packs nor signs again).
"${builder[@]}" --mac dir
"${builder[@]}" --prepackaged "$app" --mac dmg
# 3. Sign the dmg, notarize it once and staple the dmg and the app.
codesign --force --sign "$YAK_SIGNING_IDENTITY" --timestamp "$dmg"
if [ -n "${APPLE_API_KEY:-}" ]; then
    xcrun notarytool submit "$dmg" --key "$APPLE_API_KEY" --key-id "$APPLE_API_KEY_ID" --issuer "$APPLE_API_ISSUER" --wait
    xcrun stapler staple "$dmg"
    xcrun stapler staple "$app"
fi
# 4. The zip, its blockmap and latest-mac.yml come from the stapled app, which the updater installs.
"${builder[@]}" --prepackaged "$app" --mac zip
