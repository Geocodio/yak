<?php

namespace App\Services\Threads\Api;

/**
 * Makes a sandbox command stop at its limit inside the sandbox. The host's limit only stops the `incus exec` client,
 * and the script would go on there. When GNU `timeout` exists in the sandbox the command runs under it (TERM at the
 * limit, KILL 3 seconds later, both to the whole process group); without it the command runs as it is and only the
 * host's limit applies. The command is an argument list and never part of the wrapper's text.
 *
 * A command that ends in time behaves as before, background processes it leaves behind included.
 */
final class TimeLimit
{
    /** Seconds the host waits beyond the limit inside the sandbox before it gives up on the exec itself. */
    public const HOST_RESERVE_SECONDS = 5;

    /** The exit code of the wrapper when `timeout` stopped the command at or after its limit. */
    public const TIMED_OUT = 198;

    /** Arguments: seconds, then the command. 124 and 137 count as the limit only when the time has passed. */
    public const SCRIPT = <<<'BASH'
seconds=$1
shift
command -v timeout >/dev/null 2>&1 || exec "$@"
started=$SECONDS
timeout --kill-after=3 "$seconds" "$@"
code=$?
if { [ "$code" -eq 124 ] || [ "$code" -eq 137 ]; } && [ $((SECONDS - started)) -ge "$seconds" ]; then
  exit 198
fi
exit "$code"
BASH;

    /**
     * @param  list<string>  $command
     * @return list<string>
     */
    public static function command(int $seconds, array $command): array
    {
        return ['bash', '-c', self::SCRIPT, 'yak-time-limit', (string) $seconds, ...$command];
    }

    /** The limit the host's exec should have for a command limited to `$seconds` inside the sandbox. */
    public static function hostSeconds(int $seconds): int
    {
        return $seconds + self::HOST_RESERVE_SECONDS;
    }
}
