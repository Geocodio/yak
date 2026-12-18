#!/bin/bash
# Runs a process for cbox-init with its output appended to the per-program files under
# /app/storage/logs, which cbox-init cannot write itself:
#
#   run-logged [--worker] LOG ERROR_LOG COMMAND [ARGUMENT...]
#
# stdout goes to LOG, stderr to ERROR_LOG, or to LOG as well when ERROR_LOG is "-". The files live in
# /app/storage/logs, or in RUN_LOGGED_DIRECTORY when that is set.
#
# cbox-init stops a process by signalling its whole process group. A queue worker must get that
# SIGTERM alone: it finishes the job in hand, and a child the job waits for (a Remotion render, an
# `incus exec` into a sandbox) would die mid-job if it got the signal too. With --worker the
# command runs in a process group of its own, SIGTERM is passed to the command only, and SIGUSR1
# (the worker's shutdown.kill_signal) kills the command's whole group once its stop window is over.
set -euo pipefail

# cbox-init starts this as root. It switches to www-data here with the supplementary groups
# entrypoint.sh gave www-data (incus-admin for the Incus socket, the credential broker's group);
# cbox-init's own `user:` would drop them. setpriv execs, so the pid and process group cbox-init
# signals stay this script's, and the log files are opened as www-data.
if [ "$(id -u)" = 0 ]; then
    exec setpriv --reuid=www-data --regid=www-data --init-groups -- "$0" "$@"
fi

worker=false
if [ "${1:-}" = "--worker" ]; then
    worker=true
    shift
fi

log_directory="${RUN_LOGGED_DIRECTORY:-/app/storage/logs}"
log="$log_directory/$1"
error_log="$log_directory/$2"
[ "$2" = "-" ] && error_log="$log"
shift 2

if [ "$worker" = false ]; then
    exec "$@" >> "$log" 2>> "$error_log"
fi

# This script leads the group cbox-init made for it, so the background child is not a group
# leader and setsid gives it a new session without forking: $! is the command's own pid.
setsid "$@" >> "$log" 2>> "$error_log" < /dev/null &
child=$!

trap 'kill -TERM "$child" 2> /dev/null || true' TERM INT QUIT
trap 'kill -KILL -- "-$child" 2> /dev/null || true' USR1

# wait returns early whenever a trapped signal arrives, so wait again until the command is gone.
status=0
while true; do
    wait "$child" && status=0 || status=$?
    kill -0 "$child" 2> /dev/null || break
done

exit "$status"
