#!/usr/bin/env bash
# Builds the signed Yak.app and its dmg and zip into desktop/shell/release/. The same steps run in
# CI and on a Mac. Needs YAK_TEAM_ID, YAK_QUICK_BUNDLE_ID, YAK_DESKTOP_BUNDLE_ID, YAK_SIGNING_IDENTITY
# and YAK_UPDATE_URL. Notarization runs when APPLE_API_KEY (a path), APPLE_API_KEY_ID and
# APPLE_API_ISSUER are set, and is skipped otherwise.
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
npx electron-builder --config electron-builder.config.cjs --mac dmg zip --arm64 --publish never
