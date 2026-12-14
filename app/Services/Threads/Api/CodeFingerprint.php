<?php

namespace App\Services\Threads\Api;

use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A hash of the code in a thread's sandbox: the git tree of each checkout's working tree, untracked files included,
 * joined with the checkout's path so that swapping two checkouts changes the value. The newest value is kept on the
 * thread, and a change of it is published to the thread page when the thread has API requests.
 *
 * Git runs on a temporary copy of the index and writes into a temporary object directory, so the real index, the
 * working tree and the object store stay as they are, and no lock file of ours can stop the agent's own git. A
 * failure of any kind gives null, and a null never counts as a change.
 */
class CodeFingerprint
{
    /** Seconds one fingerprint may take, all checkouts together. */
    public const TIMEOUT_SECONDS = 20;

    /** Argument: the checkout directory. Prints the tree id of its working tree. */
    private const SCRIPT = <<<'BASH'
temporary=$(mktemp -d "${TMPDIR:-/tmp}/yak-fingerprint.XXXXXX") || exit 125
trap 'rm -rf "$temporary"' EXIT
trap 'exit 143' HUP INT TERM
cd "$1" || exit 125
objects=$(cd "$(git rev-parse --git-path objects)" && pwd) || exit 125
index=$(git rev-parse --git-path index) || exit 125
alternates=$objects
if [ -f "$objects/info/alternates" ]; then
  while IFS= read -r line; do
    case "$line" in /*) alternates="$alternates:$line" ;; esac
  done < "$objects/info/alternates"
fi
[ -f "$index" ] && cp "$index" "$temporary/index"
mkdir "$temporary/objects" || exit 125
export GIT_OPTIONAL_LOCKS=0 GIT_INDEX_FILE="$temporary/index" GIT_OBJECT_DIRECTORY="$temporary/objects" GIT_ALTERNATE_OBJECT_DIRECTORIES="$alternates"
git -c core.fsmonitor=false -c core.hooksPath=/dev/null add -A >/dev/null || exit 1
git -c core.fsmonitor=false -c core.hooksPath=/dev/null write-tree
BASH;

    public function __construct(private readonly SandboxManager $sandboxes, private readonly ApiRequests $requests) {}

    /**
     * Stores the fingerprint on the thread and returns it; null when it could not be made.
     */
    public function take(Thread $thread): ?string
    {
        try {
            $value = $this->compute($thread);

            if ($value !== null) {
                $this->keep($thread, $value);
            }

            return $value;
        } catch (Throwable $exception) {
            Log::warning('A code fingerprint could not be taken.', ['exception' => $exception::class, 'threadId' => $thread->id]);

            return null;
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

            $result = $this->sandboxes->exec($thread, ['bash', '-c', self::SCRIPT, 'yak-fingerprint', $directory], null, [], $seconds);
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
     * working directory.
     *
     * @return array<string, string>
     */
    private function checkouts(Thread $thread): array
    {
        $rows = $thread->repositories()->where('setup_status', RepositorySetupStatus::Ready->value)->get();
        $primary = $thread->repositories()->where('role', RepositoryRole::Primary->value)->value('sandbox_path') ?? (string) config('yak.sandbox.workspace_path', '/workspace');
        $checkouts = [$primary => '.'];

        foreach ($rows as $row) {
            if ($row->role !== RepositoryRole::Primary) {
                $checkouts[$row->sandbox_path] = $row->sandbox_path;
            }
        }

        ksort($checkouts, SORT_STRING);

        return $checkouts;
    }
}
