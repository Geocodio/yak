<?php

namespace App\Services\Threads\Holds;

use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use Throwable;

/**
 * The Claude settings files of a thread's sandbox as they were before any agent ran there: the sha256 of each, or
 * 'absent'. Recorded once, at the thread's first runner start, and passed in every start after it, so a file the
 * agent wrote is never taken as the baseline. A thread that shares its parent's sandbox uses the parent's.
 */
class SettingsBaseline
{
    public function __construct(private readonly SandboxManager $sandbox) {}

    /**
     * @param  list<string>  $settingSources
     * @return array<string, string>
     */
    public function for(Thread $thread, string $workingDirectory, array $settingSources): array
    {
        $owner = $thread->sharesParentSandbox() && $thread->parent !== null ? $thread->parent : $thread;
        $files = self::files($thread, $workingDirectory, $settingSources);
        $stored = $owner->settings_baseline ?? [];
        $missing = array_values(array_diff($files, array_keys($stored)));

        if ($missing !== []) {
            try {
                $read = $this->read($thread, $missing);
            } catch (Throwable) {
                // Nothing is stored, so the next start reads again; this start counts the files as unreadable and stops.
                return array_intersect_key($stored + array_fill_keys($missing, 'unreadable'), array_flip($files));
            }

            // Read only once per file: a later start reuses what was stored, never the files as they are then.
            $stored += $read;
            $owner->forceFill(['settings_baseline' => $stored])->save();
        }

        return array_intersect_key($stored, array_flip($files));
    }

    /**
     * @param  list<string>  $settingSources
     * @return list<string>
     */
    public static function files(Thread $thread, string $workingDirectory, array $settingSources): array
    {
        $files = [];

        if (in_array('user', $settingSources, true)) {
            $files[] = rtrim($thread->claude_config_dir, '/') . '/settings.json';
        }

        if (in_array('project', $settingSources, true)) {
            $files[] = rtrim($workingDirectory, '/') . '/.claude/settings.json';
        }

        if (in_array('local', $settingSources, true)) {
            $files[] = rtrim($workingDirectory, '/') . '/.claude/settings.local.json';
        }

        return $files;
    }

    /**
     * @param  list<string>  $files
     * @return array<string, string>
     */
    private function read(Thread $thread, array $files): array
    {
        $script = 'for f in "$@"; do if [ ! -e "$f" ]; then echo "absent $f"; elif h=$(sha256sum "$f" 2>/dev/null); then echo "${h%% *} $f"; else echo "unreadable $f"; fi; done';
        $output = $this->sandbox->exec($thread, ['sh', '-c', $script, 'sh', ...$files], timeout: 30)->output();
        $read = [];

        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            [$state, $file] = array_pad(explode(' ', $line, 2), 2, '');

            if (in_array($file, $files, true)) {
                $read[$file] = $state;
            }
        }

        // A file the sandbox did not answer for counts as unreadable, which stops the session.
        return $read + array_fill_keys($files, 'unreadable');
    }
}
