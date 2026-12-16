#!/usr/bin/env bash
# Builds the Release Yak Quick.app into desktop/shell/build/quick/ so electron-builder can embed it.
set -euo pipefail
quick="$(cd "$(dirname "$0")/../../quick" && pwd)"
output="$(cd "$(dirname "$0")/.." && pwd)/build/quick"

if [ ! -f "$quick/Config.xcconfig" ]; then
    echo "missing $quick/Config.xcconfig: copy Config.example.xcconfig and fill in your values" >&2
    exit 1
fi

cd "$quick"
xcodegen generate
rm -rf "$output"
mkdir -p "$output"
arguments=(-project YakQuick.xcodeproj -scheme YakQuick -configuration Release -derivedDataPath "$output/derived")
# YAK_VERSION stamps the marketing version. A Developer ID identity signs by hand, which needs no
# provisioning profile; without one Xcode signs automatically.
[ -n "${YAK_VERSION:-}" ] && arguments+=("MARKETING_VERSION=$YAK_VERSION")
if [ -n "${YAK_SIGNING_IDENTITY:-}" ]; then
    arguments+=(CODE_SIGN_STYLE=Manual "CODE_SIGN_IDENTITY=$YAK_SIGNING_IDENTITY")
else
    arguments+=(-allowProvisioningUpdates)
fi
xcodebuild "${arguments[@]}" build
cp -R "$output/derived/Build/Products/Release/Yak Quick.app" "$output/Yak Quick.app"
rm -rf "$output/derived"
