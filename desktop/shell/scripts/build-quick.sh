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
xcodebuild -project YakQuick.xcodeproj -scheme YakQuick -configuration Release \
    -derivedDataPath "$output/derived" -allowProvisioningUpdates build
cp -R "$output/derived/Build/Products/Release/Yak Quick.app" "$output/Yak Quick.app"
rm -rf "$output/derived"
