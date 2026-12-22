#!/usr/bin/env bash
# Root setup for every container of this image, then the role the command names:
#
#   all, supervisord or none  every process (docker/cbox-init/all.yaml), after migrating
#   web                       nginx, php-fpm, Reverb, the scheduler, thread drivers, credential socket
#   worker                    every queue worker
#   migrate                   php artisan migrate, then exit
#   anything else             run as a plain command
#
# web and worker never migrate: `migrate` runs once, before their containers start. The
# processes start through the base image's entrypoint, which renders nginx and php-fpm from the
# NGINX_*/PHP_FPM_* environment and then becomes cbox-init.
set -e

# This script is PID 1, which ignores a SIGTERM it has no trap for: a container stopped while it starts would start its
# workers anyway. Bash runs the trap once the current command has ended, and the exec at the end drops it.
trap 'exit 143' TERM

case "${1:-all}" in
    all | supervisord) role=all ;;
    web | worker | migrate) role="$1" ;;
    *) role=command ;;
esac

# The deploy starts these workers beside those of the release before. They take no job while this file is there (App\Listeners\
# HoldJobsUntilOldWorkersStop); the deploy removes it. Only a new container gets it: a restart finds the file below.
if [ "$role" = worker ] && [ "${YAK_HOLD_JOBS:-false}" = true ] && [ ! -e /etc/yak-deployed-at ]; then
    touch /etc/yak-holds-jobs
fi

# The time of the deploy, for the version in the sidebar. The file lives in the container's own layer:
# a restart keeps it, and a new container writes a new one.
[ -s /etc/yak-deployed-at ] || date -u +%Y-%m-%dT%H:%M:%SZ > /etc/yak-deployed-at

# /data is owned by www-data — that's where artifacts get written by the queue worker.
chown -R www-data:www-data /data
chmod -R 750 /data

chown -R www-data:www-data /app/bootstrap/cache /app/storage
chmod -R 775 /app/storage

# Claude Max config (shared across sandboxes). Mounted from host; the queue
# worker reads it as www-data and pushes it into each new sandbox container.
chown -R www-data:www-data /home/yak/.claude

# www-data's HOME is /var/www — ensure it owns the dotfile dirs it needs
# (incus client writes ~/.config/incus/, npm writes ~/.npm, etc.).
# Pre-create the incus config dir so the Docker HEALTHCHECK (which runs
# as root by default) can't beat us to it and leave a root-owned dir
# that www-data then can't read.
mkdir -p /var/www/.cache /var/www/.config/incus /var/www/.local /var/www/.npm
chown www-data:www-data /var/www
chown -R www-data:www-data /var/www/.cache /var/www/.config /var/www/.local /var/www/.npm 2>/dev/null || true

# Add www-data to the Incus group on the host so the worker can talk to the
# Incus Unix socket. The host's incus-admin GID is detected from the mounted
# socket so it survives Incus reinstalls/upgrades.
if [ -S /var/lib/incus/unix.socket ]; then
    INCUS_GID=$(stat -c '%g' /var/lib/incus/unix.socket)
    if ! getent group incus-admin > /dev/null 2>&1; then
        groupadd -g "$INCUS_GID" incus-admin
    fi
    usermod -aG incus-admin www-data 2>/dev/null || true
fi

# The credential socket directory is owned by root, mode 2770, in the broker's group. The group id comes
# from the mounted directory; www-data joins it so the app can bind the socket inside. The directory is
# fixed once here as root, before any www-data process runs. The socket itself is never chowned or chmodded.
CRED_DIR=$(dirname "${YAK_THREADS_CREDENTIAL_SOCKET:-/var/lib/yak/credentials/redeem.sock}")
if [ -d "$CRED_DIR" ]; then
    CRED_GID=$(stat -c '%g' "$CRED_DIR")
    if ! getent group "$CRED_GID" > /dev/null 2>&1; then
        groupadd -g "$CRED_GID" yak-broker
    fi
    usermod -aG "$CRED_GID" www-data 2>/dev/null || true
    chown root:"$CRED_GID" "$CRED_DIR"
    chmod 2770 "$CRED_DIR"
    export YAK_THREADS_CREDENTIAL_SOCKET_DIRECTORY_GID="$CRED_GID"
fi

# Pre-create the log files so no root process creates one www-data cannot write.
touch /app/storage/logs/yak-claude-worker.log \
      /app/storage/logs/yak-claude-worker-error.log \
      /app/storage/logs/yak-thread-worker.log \
      /app/storage/logs/yak-thread-worker-error.log \
      /app/storage/logs/default-worker.log \
      /app/storage/logs/scheduler.log \
      /app/storage/logs/yak.log
chown www-data:www-data /app/storage/logs/*.log

# Restore Claude config if missing (lost on container restart since /home/yak is not a volume)
#
# Pick the newest backup that actually contains OAuth credentials. Claude CLI
# sometimes writes a 50-byte `{"firstStartTime": ...}` stub before it has
# credentials, and its rotation snapshots that stub too. Blindly picking
# "latest by mtime" has poisoned restores before (Apr 2026). Iterate newest-
# first and take the first one with an `oauthAccount` key.
if [ ! -f /home/yak/.claude.json ] && [ -d /home/yak/.claude/backups ]; then
    VALID_BACKUP=""
    for BACKUP in $(ls -t /home/yak/.claude/backups/.claude.json.backup.* 2>/dev/null); do
        if grep -q '"oauthAccount"' "$BACKUP" 2>/dev/null; then
            VALID_BACKUP="$BACKUP"
            break
        fi
    done
    if [ -n "$VALID_BACKUP" ]; then
        cp "$VALID_BACKUP" /home/yak/.claude.json
        chown www-data:www-data /home/yak/.claude.json
        echo "Restored Claude config from $VALID_BACKUP"
    else
        echo "WARNING: no usable Claude config backup found (all backups missing oauthAccount)"
    fi
fi

# Remove any .env so Laravel reads from environment variables directly
rm -f /app/.env

# Wait for MariaDB to be ready before running migrations
echo "Waiting for database..."
for i in $(seq 1 30); do
    php artisan db:monitor --databases=mariadb > /dev/null 2>&1 && break
    sleep 2
done

if [ "$role" = all ] || [ "$role" = migrate ]; then
    php artisan migrate --force --no-interaction
    # Learn which repositories are public right away; a GitHub outage must not stop the container.
    php artisan yak:sync-repository-visibility --unknown --no-interaction || true
fi

if [ "$role" = migrate ]; then
    exit 0
fi

php artisan route:cache --no-interaction
php artisan view:cache --no-interaction

# Before workers start, jobs that workers of the previous container never finished go back to
# their queues; any other command run from this image must leave them alone, since workers may be live.
# A worker container requeues only when the deploy sets YAK_REQUEUE_ORPHANS=true, because the
# requeue takes every reserved job and the workers of a retiring release may still hold theirs.
if [ "$role" = all ] || { [ "$role" = worker ] && [ "${YAK_REQUEUE_ORPHANS:-false}" = true ]; }; then
    php artisan yak:queue:requeue-orphans --no-interaction || true
fi

if [ "$role" = command ]; then
    exec "$@"
fi

# One cbox-init process graph per role: docker/cbox-init/{all,web,worker}.yaml.
export CBOX_INIT_CONFIG="/etc/cbox-init/yak/$role.yaml"
exec /usr/local/bin/docker-entrypoint.sh cbox-init
