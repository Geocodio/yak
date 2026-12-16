#!/usr/bin/env bash
# Writes desktop/quick/Config.xcconfig from the environment, for a build without a hand-made file.
set -euo pipefail
quick="$(cd "$(dirname "$0")/../../quick" && pwd)"

for name in YAK_TEAM_ID YAK_QUICK_BUNDLE_ID YAK_DESKTOP_BUNDLE_ID; do
    if [ -z "${!name:-}" ]; then
        echo "refusing to write Config.xcconfig: $name is not set" >&2
        exit 1
    fi
done

cat > "$quick/Config.xcconfig" <<CONFIG
YAK_TEAM_ID = $YAK_TEAM_ID
YAK_BUNDLE_ID = $YAK_QUICK_BUNDLE_ID
YAK_DISPLAY_NAME = ${YAK_QUICK_DISPLAY_NAME:-Yak Quick}
YAK_SHELL_BUNDLE_ID = $YAK_DESKTOP_BUNDLE_ID
CONFIG
