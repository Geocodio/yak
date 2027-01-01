#!/usr/bin/env bash
# Gets the preview ready to demo the review feature with seeded data (see "Demo the review feature in a preview" in
# docs/development.md). Called by cold_start and checkout_refresh in preview.yml; safe to run twice.
# Usage: preview-demo.sh [restart-worker]
set -euo pipefail

cd /workspace

# Sets KEY=VALUE in .env: replaces the key's own line when it holds another value, appends the line when it is missing.
# Touches no other line, and prints none.
set_env() {
    local key=$1 value=$2
    if grep -q "^${key}=" .env; then
        grep -q "^${key}=${value}\$" .env || sed -i "s|^${key}=.*|${key}=${value}|" .env
    else
        printf '\n%s=%s\n' "$key" "$value" >> .env
    fi
}

[ -f .env ] || cp .env.example .env
# The Preview panel shows the app in a frame on another site, where a browser only sends a Secure, SameSite=None,
# partitioned cookie; without it every page loses its session and bounces to sign-in.
set_env SESSION_SAME_SITE none
set_env SESSION_SECURE_COOKIE true
set_env SESSION_PARTITIONED_COOKIE true
# Yak's preview proxy strips any cookie named yak-session before it reaches a sandbox, so it can't leak the
# dashboard's session. This app is Yak too, so its own session cookie needs another name or it never comes back.
set_env SESSION_COOKIE yak-preview-app-session
# The "View changes" range of a review is read from a cache the seeder fills; the page only needs an installation to be set.
grep -Eq '^YAK_GITHUB_INSTALLATION_ID=[^[:space:]]+' .env || set_env YAK_GITHUB_INSTALLATION_ID 1
# Sample Linear tickets, which never leave this sandbox.
set_env YAK_LINEAR_DEMO true

# A sandbox that wakes up starts the web server by itself, so the database has to come back by itself too.
docker compose ps -q mariadb | xargs -r docker update --restart unless-stopped >/dev/null

# The database container needs a moment after `docker compose up`.
for _ in $(seq 1 60); do
    php artisan migrate:status --no-interaction >/dev/null 2>&1 && break
    sleep 2
done

php artisan migrate --force --no-interaction
php artisan db:seed --class=RedesignDemoSeeder --force --no-interaction

# One queue worker, so an action that only touches the database (a rating, an answer) completes. A refresh restarts it
# to load the new code. Without --timeout=0 the worker also has an alarm of 60 seconds while it waits for a job, which
# ends it when the sandbox wakes up from a pause.
if [ "${1:-}" = restart-worker ]; then
    pkill -f '^php artisan queue:work' || true
    # It ends after the job it is in. Until then the check below would still find it and start no new one.
    for _ in $(seq 1 60); do
        pgrep -f '^php artisan queue:work' >/dev/null || break
        sleep 1
    done
fi
if ! pgrep -f '^php artisan queue:work' >/dev/null; then
    nohup php artisan queue:work --sleep=1 --tries=1 --timeout=0 >> storage/logs/preview-queue.log 2>&1 < /dev/null &
fi
