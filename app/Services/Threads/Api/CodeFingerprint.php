<?php

namespace App\Services\Threads\Api;

use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A hash of the code in a thread's sandbox: the git tree of each checkout's working tree, untracked files included,
 * joined with the checkout's path so that swapping two checkouts changes the value. The newest value is kept on the
 * thread, and a change of it is published to the thread page when the thread has API requests.
 *
 * Git runs on a temporary copy of the index (same modification time, so git's check for files that changed in the
 * moment of the last index write still works) and writes into a temporary object directory, so the real index, the
 * working tree and the object store stay as they are, and no lock file of ours can stop the agent's own git. Hooks,
 * fsmonitor, a split index and every configured filter (git-lfs, or any command) are switched off for our git calls.
 * A failure of any kind gives null, and a null never counts as a change. One fingerprint runs per thread at a time:
 * a second one waits a short while for the first and gives null when it does not get its turn.
 *
 * Limits: the first value of a thread is stored without an event. A repository inside a checkout that has no commit
 * makes `git add -A` fail, so the value is null every time and no "code changed" note appears. Changes inside a
 * nested repository or a submodule are seen only through its HEAD. A huge untracked file can use up the 20 seconds.
 * Paths with a colon in the alternates of a repository give null. Filters are switched off by name, which needs git
 * 2.31 for `GIT_CONFIG_COUNT`; an older git gives null. The 20 seconds are enforced inside the sandbox
 * (`TimeLimit`) when it has `timeout`, and the host waits 5 seconds longer. After a KILL of the whole run, which
 * nothing here sends, a directory in the temporary folder stays for an hour.
 */
class CodeFingerprint
{
    /** Seconds one fingerprint may take, all checkouts together. */
    public const TIMEOUT_SECONDS = 20;

    /** Seconds a second fingerprint of the same thread waits for the first. */
    public const LOCK_WAIT_SECONDS = 10;

    /** The lock outlives the longest fingerprint: its 20 seconds plus the host's reserve. */
    private const LOCK_SECONDS = 60;

    /**
     * Argument: the checkout directory. Prints the tree id of its working tree. The temporary directory is removed
     * on every exit, also after HUP, INT and TERM, which stop the running git first. The cleanup ignores further signals:
     * `timeout` sends TERM to the script and then to its whole group, and a second TERM inside the EXIT trap would end it
     * before the removal. The signal trap calls the cleanup itself, because a signal that arrives as the EXIT trap starts,
     * before the signals are ignored, ends that trap for good. After a KILL nothing runs: the
     * directory stays until the next run removes it, once it is an hour old. The script exits 1 when git does not take
     * settings from the environment (git before 2.31), because then filters and a split index would not be switched off. It reads back a key that nobody else sets.
     */
    public const SCRIPT = <<<'BASH'
base="${TMPDIR:-/tmp}"
find "$base" -maxdepth 1 -type d -name 'yak-fingerprint.*' -user "$(id -u)" -mmin +60 -exec rm -rf {} + 2>/dev/null
temporary=$(mktemp -d "$base/yak-fingerprint.XXXXXX") || exit 125
pid=
cleanup() {
  trap '' HUP INT TERM
  if [ -n "$pid" ]; then
    kill "$pid" 2>/dev/null
    wait "$pid" 2>/dev/null
  fi
  rm -rf "$temporary"
}
trap cleanup EXIT
trap 'cleanup; exit 143' HUP INT TERM
run() {
  "$@" &
  pid=$!
  wait "$pid"
  status=$?
  pid=
  return $status
}
cd "$1" || exit 125
objects=$(cd "$(git rev-parse --git-path objects)" && pwd) || exit 125
index=$(git rev-parse --git-path index) || exit 125
case "$objects" in *:*) exit 1 ;; esac
alternates=$objects
if [ -f "$objects/info/alternates" ]; then
  while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in
      '' | '#'*) continue ;;
      *:* | '"'*) exit 1 ;;
      /*) alternates="$alternates:$line" ;;
      *) line=$(cd "$objects/$line" 2>/dev/null && pwd) && alternates="$alternates:$line" ;;
    esac
  done < "$objects/info/alternates"
fi
count=0
setting() {
  export "GIT_CONFIG_KEY_$count=$1" "GIT_CONFIG_VALUE_$count=$2"
  count=$((count + 1))
}
while IFS= read -r -d '' name; do
  filter=${name%.*}
  setting "$filter.clean" ""
  setting "$filter.process" ""
  setting "$filter.required" false
done < <(git config -z --name-only --get-regexp '^filter\.')
setting core.fsmonitor false
setting core.hooksPath /dev/null
setting core.splitIndex false
setting yak.fingerprint.environment 1
export GIT_CONFIG_COUNT=$count
[ "$(git config --get yak.fingerprint.environment)" = 1 ] || exit 1
if [ -f "$index" ]; then
  cp -p "$index" "$temporary/index" || exit 125
fi
mkdir "$temporary/objects" || exit 125
export GIT_OPTIONAL_LOCKS=0 GIT_INDEX_FILE="$temporary/index" GIT_OBJECT_DIRECTORY="$temporary/objects" GIT_ALTERNATE_OBJECT_DIRECTORIES="$alternates"
run git add -A >/dev/null || exit 1
run git write-tree > "$temporary/tree" || exit 1
cat "$temporary/tree"
BASH;

    public function __construct(private readonly SandboxManager $sandboxes, private readonly ApiRequests $requests, private readonly ApiRequestCards $cards, private readonly int $lockWaitSeconds = self::LOCK_WAIT_SECONDS) {}

    /**
     * Stores the fingerprint on the thread and returns it; null when it could not be made.
     */
    public function take(Thread $thread, ?int $waitSeconds = null): ?string
    {
        $lock = Cache::lock("code-fingerprint:{$thread->id}", self::LOCK_SECONDS);

        try {
            $lock->block($waitSeconds ?? $this->lockWaitSeconds);
        } catch (Throwable) {
            return null;
        }

        try {
            $value = $this->compute($thread);

            if ($value !== null) {
                $this->keep($thread, $value);
            }

            return $value;
        } catch (Throwable $exception) {
            Log::warning('A code fingerprint could not be taken.', ['exception' => $exception::class, 'threadId' => $thread->id]);

            return null;
        } finally {
            $lock->release();
        }
    }

    private function keep(Thread $thread, string $value): void
    {
        $previous = Thread::withoutGlobalScopes()->whereKey($thread->id)->value('code_fingerprint');

        if ($previous === $value) {
            return;
        }

        Thread::withoutGlobalScopes()->whereKey($thread->id)->update(['code_fingerprint' => $value]);
        $thread->code_fingerprint = $value;

        if ($previous !== null && $thread->apiRequests()->exists()) {
            $this->requests->publishQuietly($thread);
            $this->cards->republishLatest($thread);
        }
    }

    private function compute(Thread $thread): ?string
    {
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        $text = '';

        foreach ($this->checkouts($thread) as $path => $directory) {
            $seconds = (int) ceil($deadline - microtime(true));

            if ($seconds < 1) {
                return null;
            }

            $command = TimeLimit::command($seconds, ['bash', '-c', self::SCRIPT, 'yak-fingerprint', $directory]);
            $result = $this->sandboxes->exec($thread, $command, null, [], TimeLimit::hostSeconds($seconds));
            $tree = trim($result->output());

            if ($result->failed() || preg_match('/\A[0-9a-f]{40,64}\z/D', $tree) !== 1) {
                return null;
            }

            $text .= "{$path}\0{$tree}\n";
        }

        return hash('sha256', $text);
    }

    /**
     * The directory of each checkout by its path, in the order of the paths. The primary checkout is the sandbox's
     * working directory when the thread has no row for it.
     *
     * @return array<string, string>
     */
    private function checkouts(Thread $thread): array
    {
        $rows = $thread->repositories()->where('setup_status', RepositorySetupStatus::Ready->value)->get();
        $primary = $thread->repositories()->where('role', RepositoryRole::Primary->value)->value('sandbox_path');
        $checkouts = $primary === null ? [(string) config('yak.sandbox.workspace_path', '/workspace') => '.'] : [$primary => $primary];

        foreach ($rows as $row) {
            if ($row->role !== RepositoryRole::Primary) {
                $checkouts[$row->sandbox_path] = $row->sandbox_path;
            }
        }

        ksort($checkouts, SORT_STRING);

        return $checkouts;
    }
}
