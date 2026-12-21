<?php

namespace App\Services\Threads\Holds;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Threads\ThreadCommands;
use RuntimeException;

/**
 * The Claude settings files a thread's session may run with, as hashes the runner compares the files against. The
 * baseline never comes from the sandbox, where the agent can write, nor from the thread's branch: the project file is
 * the one at the head of the default branch, fetched from GitHub; a checkout whose file differs does not run; the local file is never committed, so any copy is the agent's; Yak writes
 * no user settings file. It belongs to the sandbox owner: the parent, for a research sub-thread in its parent's sandbox.
 */
class SettingsBaseline
{
    public const ABSENT = 'absent';

    public const PROJECT_FILE = '.claude/settings.json';

    public function __construct(private readonly AppService $github) {}

    public static function owner(Thread $thread): Thread
    {
        return $thread->sharesParentSandbox() && $thread->parent !== null ? $thread->parent : $thread;
    }

    /** True when a runner of this sandbox once saw a settings file differ from the baseline. */
    public static function changedOnce(Thread $thread): bool
    {
        return $thread->settings_changed_at !== null || self::owner($thread)->settings_changed_at !== null;
    }

    /**
     * Fetches the owner's baseline when it has none. Runs in a job; throws when GitHub does not answer, and the turn
     * waits and tries again, so a thread never runs on a baseline taken from its sandbox.
     */
    public function ensure(Thread $thread): void
    {
        $owner = self::owner($thread);

        if ($owner->settings_baseline !== null) {
            // The content only serves the card of a stop, so the turn runs without it when GitHub does not answer.
            rescue(fn () => $this->fillContent($owner));

            return;
        }

        $this->store($owner, $this->defaultBranchFile($owner));
    }

    /** Fetches the content of a baseline kept as a hash alone, from the commit it came from. */
    private function fillContent(Thread $owner): void
    {
        $hash = $owner->settings_baseline['project'] ?? self::ABSENT;
        $repository = $owner->hasRepository() ? Repository::query()->where('slug', $owner->repo)->first() : null;

        if ($hash === self::ABSENT || $owner->settings_baseline_content !== null || $owner->settings_baseline_commit === null || $repository === null) {
            return;
        }

        $content = $this->github->getFileContents((int) config('yak.channels.github.installation_id'), (string) $repository->github_full_name, self::PROJECT_FILE, $owner->settings_baseline_commit);

        if (self::hashOf($content) === $hash) {
            // A reset may have stored another baseline while GitHub answered.
            Thread::query()->withoutGlobalScopes()->whereKey($owner->id)->where('settings_baseline_commit', $owner->settings_baseline_commit)->update(['settings_baseline_content' => $content]);
        }
    }

    /**
     * Stores the owner's baseline from the default branch's file.
     *
     * @param  array{commit: string|null, content: string|null}  $file
     */
    public function store(Thread $owner, array $file): void
    {
        $owner->forceFill([
            'settings_baseline' => ['project' => self::hashOf($file['content'])],
            'settings_baseline_content' => $file['content'],
            'settings_baseline_commit' => $file['commit'],
            'settings_accepted' => null,
        ])->save();
    }

    /** The baseline hash of a project settings file's content, or 'absent' for none. */
    public static function hashOf(?string $content): string
    {
        return $content === null ? self::ABSENT : hash('sha256', $content);
    }

    /** Whether a runner line names the checkout's project settings file, the one file a person may accept a change to. */
    public static function isProjectFile(?string $file): bool
    {
        return $file === ThreadCommands::WORKING_DIRECTORY . '/' . self::PROJECT_FILE;
    }

    /** The project file the session compares against: an accepted change, or else the default branch's file. */
    public static function comparedContent(Thread $owner): ?string
    {
        return $owner->settings_accepted !== null ? $owner->settings_accepted['content'] : $owner->settings_baseline_content;
    }

    /** Whether Yak holds the very content the session compares against, so a diff from it says what changed. */
    public static function knowsComparedContent(Thread $owner): bool
    {
        return self::hashOf(self::comparedContent($owner)) === ($owner->settings_accepted['project'] ?? $owner->settings_baseline['project'] ?? null);
    }

    /**
     * Why nobody may accept what the settings check saw, from the content alone, or null when a person may. The page, the
     * request and the job all ask here.
     *
     * @return 'too_large'|'other_file'|'unreadable'|'turns_auto_mode_off'|'baseline_unknown'|null
     */
    public static function acceptBlockedReason(Thread $owner): ?string
    {
        $stop = $owner->settings_stop;

        return match (true) {
            $stop === null => null,
            $stop['isTooLarge'] => 'too_large',
            ! self::isProjectFile($stop['file']) => 'other_file',
            self::stopHash($stop) === null, self::parse($stop['content']) === null => 'unreadable',
            self::turnsAutoModeOff($stop['content']) => 'turns_auto_mode_off',
            ! self::knowsComparedContent($owner) => 'baseline_unknown',
            self::parse(self::comparedContent($owner)) === null => 'unreadable',
            default => null,
        };
    }

    public static function acceptBlockedMessage(string $reason): string
    {
        return match ($reason) {
            'too_large' => 'The changed file is too large to show, so it cannot be accepted.',
            'other_file' => 'Only a change to .claude/settings.json can be accepted.',
            'turns_auto_mode_off' => 'This change turns auto mode off, so it cannot be accepted.',
            'baseline_unknown' => 'Yak cannot show what changed, so it cannot be accepted.',
            default => 'The settings file cannot be read, so the change cannot be accepted.',
        };
    }

    /**
     * A settings file's content as the runner parses it: one leading byte order mark dropped, then strict JSON. No file is
     * no settings. Null when it is not a JSON object, which every caller treats as a change nobody may accept.
     *
     * @return array<array-key, mixed>|null
     */
    private static function parse(?string $content): ?array
    {
        if ($content === null) {
            return [];
        }

        $json = str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
        $settings = str_starts_with(ltrim($json), '{') ? json_decode($json, true) : null;

        return is_array($settings) ? $settings : null;
    }

    /** Whether a settings file's content turns auto mode off, as the runner reads it: a file nobody can parse counts too. */
    public static function turnsAutoModeOff(?string $content): bool
    {
        $settings = self::parse($content);

        if ($settings === null) {
            return true;
        }

        $permissions = is_array($settings['permissions'] ?? null) ? $settings['permissions'] : [];

        return array_key_exists('disableAutoMode', $settings) || array_key_exists('disableAutoMode', $permissions)
            || (array_key_exists('defaultMode', $permissions) && $permissions['defaultMode'] !== 'auto');
    }

    /**
     * The hash of what the settings check saw, or null when a person cannot read it: too large, unreadable or unknown.
     *
     * @param  array{content: string|null, isAbsent: bool, isTooLarge: bool}|null  $stop
     */
    public static function stopHash(?array $stop): ?string
    {
        return $stop === null || $stop['isTooLarge'] || ($stop['content'] === null && ! $stop['isAbsent']) ? null : self::hashOf($stop['content']);
    }

    /**
     * Whether two settings files differ in more than their allow rules, such as a hook or an environment value. A file
     * nobody can parse may hold anything, so it counts.
     */
    public static function changesMoreThanAllowRules(?string $from, ?string $to): bool
    {
        $rest = function (?string $content): ?array {
            $settings = self::parse($content);

            if ($settings === null) {
                return null;
            }

            if (is_array($settings['permissions'] ?? null)) {
                // Only a list of rules is one the panel can name.
                if (self::isRuleList($settings['permissions']['allow'] ?? [])) {
                    unset($settings['permissions']['allow']);
                }

                if ($settings['permissions'] === []) {
                    unset($settings['permissions']);
                }
            }

            return self::sortKeys($settings);
        };

        $before = $rest($from);
        $after = $rest($to);

        return $before === null || $after === null || $before !== $after;
    }

    /**
     * The allow rules one settings file has and the other lacks, for a person deciding on a change.
     *
     * @return list<string>
     */
    public static function addedAllowRules(?string $from, ?string $to): array
    {
        $rules = function (?string $content): array {
            $permissions = self::parse($content)['permissions'] ?? null;
            $allow = is_array($permissions) ? ($permissions['allow'] ?? []) : [];

            return is_array($allow) ? array_values(array_filter($allow, is_string(...))) : [];
        };

        return array_values(array_unique(array_diff($rules($to), $rules($from))));
    }

    private static function isRuleList(mixed $allow): bool
    {
        return is_array($allow) && array_is_list($allow) && array_all($allow, fn (mixed $rule): bool => is_string($rule));
    }

    /**
     * The same settings with the keys of every object in one order, so only their values count in a comparison.
     *
     * @param  array<array-key, mixed>  $settings
     * @return array<array-key, mixed>
     */
    private static function sortKeys(array $settings): array
    {
        if (! array_is_list($settings)) {
            ksort($settings);
        }

        return array_map(fn (mixed $value): mixed => is_array($value) ? self::sortKeys($value) : $value, $settings);
    }

    /**
     * Records on the sandbox owner what the settings check saw when it stopped: the file, its content and the step that
     * changed it. The first stop stays, unless a later line names the file the first did not. True when it recorded.
     *
     * @param  array<string, mixed>  $line
     */
    public static function recordStop(Thread $thread, array $line): bool
    {
        $owner = self::owner($thread);
        $file = is_string($line['file'] ?? null) ? $line['file'] : null;

        if ($owner->settings_stop !== null && ($owner->settings_stop['file'] !== null || $file === null)) {
            return false;
        }

        $owner->forceFill(['settings_stop' => [
            'file' => $file,
            'content' => is_string($line['content'] ?? null) ? $line['content'] : null,
            'isAbsent' => ($line['isAbsent'] ?? false) === true,
            'isTooLarge' => ($line['isTooLarge'] ?? false) === true,
            'toolUseId' => is_string($line['toolUseId'] ?? null) ? $line['toolUseId'] : null,
            'threadId' => $thread->id,
            'at' => now()->toIso8601String(),
            'inspection' => null,
        ]])->save();

        return true;
    }

    /**
     * The project settings file at the head of the repository's default branch, or null content when it has none. A
     * thread without a GitHub repository has no commit and no file. Throws when GitHub does not answer.
     *
     * @return array{commit: string|null, content: string|null}
     */
    public function defaultBranchFile(Thread $owner): array
    {
        $repository = $owner->hasRepository() ? Repository::query()->where('slug', $owner->repo)->first() : null;

        if ($owner->hasRepository() && $repository === null) {
            throw new RuntimeException("The settings baseline of thread {$owner->id} needs its repository {$owner->repo}.");
        }

        if ($repository === null || $repository->slug === Repository::WORKSPACE_SLUG) {
            return ['commit' => null, 'content' => null];
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $slug = (string) $repository->github_full_name;
        // Only the default branch counts: anyone who can push a branch (a contributor, an earlier session) controls its file.
        $branch = (string) $repository->default_branch;
        $commit = $this->github->getBranchHeadShaOrFail($installationId, $slug, $branch) ?? throw new RuntimeException("GitHub gave no commit for {$slug}@{$branch}.");

        return ['commit' => $commit, 'content' => $this->github->getFileContents($installationId, $slug, self::PROJECT_FILE, $commit)];
    }

    /**
     * Whether the thread's branch, as pushed to GitHub, commits a project settings file other than the default branch's.
     * A branch GitHub does not have (404) commits nothing of its own. Any other answer, an error or a timeout throws.
     */
    public function branchChangesFile(Thread $thread, ?string $defaultContent): bool
    {
        $repository = $thread->hasRepository() ? Repository::query()->where('slug', $thread->repo)->first() : null;

        if ($repository === null || $repository->slug === Repository::WORKSPACE_SLUG || $thread->branch === null || $thread->branch === $repository->default_branch) {
            return false;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $slug = (string) $repository->github_full_name;
        $commit = $this->github->getBranchHeadShaOrFail($installationId, $slug, $thread->branch);

        return $commit !== null && $this->github->getFileContents($installationId, $slug, self::PROJECT_FILE, $commit) !== $defaultContent;
    }

    /**
     * The hash of each settings file the session reads, by path, or null while the owner has no baseline yet.
     *
     * @param  list<string>  $settingSources
     * @return array<string, string>|null
     */
    public static function forStart(Thread $thread, string $workingDirectory, array $settingSources): ?array
    {
        $owner = self::owner($thread);
        $project = $owner->settings_accepted['project'] ?? $owner->settings_baseline['project'] ?? null;

        if ($project === null) {
            return null;
        }

        $directory = rtrim($workingDirectory, '/') . '/.claude';

        return array_filter([
            rtrim($thread->claude_config_dir, '/') . '/settings.json' => in_array('user', $settingSources, true) ? self::ABSENT : null,
            "{$directory}/settings.json" => in_array('project', $settingSources, true) ? $project : null,
            "{$directory}/settings.local.json" => in_array('local', $settingSources, true) ? self::ABSENT : null,
        ], fn (?string $state): bool => $state !== null);
    }
}
