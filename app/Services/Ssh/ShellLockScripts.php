<?php

namespace App\Services\Ssh;

/**
 * The two scripts that let Yak pause or end a teammate's shell in a sandbox. Every authorized_keys line forces
 * `yak-shell <userId> <web|cli>`, which moves the login into its own cgroup through the root helper `yak-shell-cg`. A
 * cgroup freezes (`cgroup.freeze`) or dies (`cgroup.kill`) as one unit, whatever the shell started.
 */
class ShellLockScripts
{
    public const WRAPPER_PATH = '/usr/local/bin/yak-shell';

    public const HELPER_PATH = '/usr/local/sbin/yak-shell-cg';

    /** Fails closed: a login that cannot be tracked is refused, because it could not be paused later. */
    public static function wrapper(): string
    {
        return <<<'SH'
#!/bin/sh
terminal=$(tty 2>/dev/null) || terminal=
if ! sudo -n /usr/local/sbin/yak-shell-cg join "$1" "$2" "$$" "$terminal" >/dev/null 2>&1; then
    echo "Yak could not start this shell. Try again in a moment." >&2
    exit 1
fi
if [ -n "$SSH_ORIGINAL_COMMAND" ]; then
    exec "${SHELL:-/bin/sh}" -c "$SSH_ORIGINAL_COMMAND"
fi
exec "${SHELL:-/bin/sh}" -l

SH;
    }

    /**
     * `list` prints `<name> <frozen 0|1> <tty>` per live shell, plus `legacy-<pid>` for a login that predates the
     * wrapper (it has no cgroup, so `kill` ends it instead of pausing it).
     */
    public static function helper(): string
    {
        return <<<'SH'
#!/bin/sh
root=/sys/fs/cgroup/yak-shells
state=/run/yak-shells
valid() {
    case "$1" in
        [0-9]*-web-[0-9]* | [0-9]*-cli-[0-9]* | legacy-[0-9]*) ;;
        *) exit 2 ;;
    esac
    case "$1" in
        *[!0-9a-z-]*) exit 2 ;;
    esac
}
command="$1"
case "$command" in
    join)
        case "$2$4" in *[!0-9]*) exit 2 ;; esac
        case "$3" in web | cli) ;; *) exit 2 ;; esac
        case "$5" in "" | /dev/pts/[0-9]*) ;; *) exit 2 ;; esac
        mkdir -p "$root" "$state" || exit 1
        name="$2-$3-$4"
        mkdir -p "$root/$name" || exit 1
        echo "$4" > "$root/$name/cgroup.procs" || exit 1
        if [ -n "$5" ]; then echo "$5" > "$state/$name.tty"; fi
        ;;
    list)
        for directory in "$root"/*/; do
            [ -d "$directory" ] || continue
            name=$(basename "$directory")
            if grep -q '^populated 0' "$directory/cgroup.events"; then
                rmdir "$directory" 2>/dev/null
                rm -f "$state/$name.tty"
                continue
            fi
            frozen=$(sed -n 's/^frozen //p' "$directory/cgroup.events")
            echo "$name $frozen $(cat "$state/$name.tty" 2>/dev/null)"
        done
        for process in /proc/[0-9]*; do
            title=$(tr '\0' ' ' < "$process/cmdline" 2>/dev/null)
            case "$title" in
                "sshd: yak@pts/"*)
                    terminal="/dev/pts/${title#sshd: yak@pts/}"
                    terminal=$(echo "$terminal" | tr -d ' ')
                    if ! grep -qs "^$terminal\$" "$state"/*.tty; then
                        echo "legacy-${process#/proc/} 0 $terminal"
                    fi
                    ;;
            esac
        done
        ;;
    warn)
        valid "$2"
        case "$2" in
            legacy-*) terminal="$3" ;;
            *) terminal=$(cat "$state/$2.tty" 2>/dev/null) ;;
        esac
        case "$terminal" in /dev/pts/[0-9]*) ;; *) exit 0 ;; esac
        cat > "$terminal" 2>/dev/null || true
        ;;
    freeze) valid "$2"; echo 1 > "$root/$2/cgroup.freeze" ;;
    thaw) valid "$2"; echo 0 > "$root/$2/cgroup.freeze" ;;
    thaw-all)
        for directory in "$root"/*/; do
            [ -d "$directory" ] && echo 0 > "$directory/cgroup.freeze"
        done
        exit 0
        ;;
    kill)
        valid "$2"
        case "$2" in
            legacy-*) kill -HUP "${2#legacy-}" ;;
            *) echo 1 > "$root/$2/cgroup.kill" ;;
        esac
        ;;
    *) exit 2 ;;
esac

SH;
    }

    /** One shell command that installs both scripts; the sandbox user has passwordless sudo. */
    public static function installCommand(): string
    {
        $install = fn (string $path, string $script): string => sprintf(
            'printf %%s %s | base64 -d | sudo -n tee %s >/dev/null && sudo -n chmod 755 %s',
            escapeshellarg(base64_encode($script)),
            $path,
            $path,
        );

        return $install(self::WRAPPER_PATH, self::wrapper()) . ' && ' . $install(self::HELPER_PATH, self::helper());
    }
}
