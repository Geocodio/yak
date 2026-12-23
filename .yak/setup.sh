#!/usr/bin/env bash
# What Yak's sandbox image lacks for this repository. Yak runs this when it builds or restores a sandbox; safe to run
# twice, and it needs no credentials.
set -euo pipefail

# The browser tests with two people start a redis-server of their own.
if ! command -v redis-server >/dev/null; then
    sudo apt-get update
    sudo DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends redis-server
    # The tests pick a free port. The packaged service would hold 6379, which Docker Compose may want.
    sudo systemctl disable --now redis-server || true
fi
