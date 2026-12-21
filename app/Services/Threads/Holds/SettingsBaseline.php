<?php

namespace App\Services\Threads\Holds;

use App\Channels\GitHub\AppService;
use App\Exceptions\SettingsBaselineUnavailable;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Threads\ThreadCommands;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The Claude settings files a thread's session may run with, as hashes the runner compares the files against. The
 * baseline never comes from the sandbox, where the agent can write, nor from the thread's branch: the project file is
 * the one at the head of the default branch, fetched from GitHub, and nothing the sandbox reports, such as the commit its work started from, adds another; a checkout whose file differs does not run; the local file is never committed, so any copy is the agent's; Yak writes
 * no user settings file. It belongs to the sandbox owner: the parent, for a research sub-thread in its parent's sandbox.
 */
class SettingsBaseline
{
    public const ABSENT = 'absent';

    public const PROJECT_FILE = '.claude/settings.json';

    /** Claude Code's managed settings, which rank above every other settings file. No sandbox has them. */
    public const MANAGED_FILES = ['/etc/claude-code/managed-settings.json', '/etc/claude-code/managed-settings.d'];

    /** What the runner says of a checkout that differs before the session ran: nobody changed the file in this session. */
    private const DIFFERS_AT_START = 'differs from the default branch';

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
        } else {
            try {
                $file = $this->defaultBranchFile($owner);
            } catch (Throwable $exception) {
                throw new SettingsBaselineUnavailable('The settings could not be read from GitHub.', previous: $exception);
            }

            $this->store($owner, $file);
        }

        // Without the list the runner refuses only the skills that grant themselves tools or hooks, so the turn runs.
        rescue(fn () => $this->fillSkills($owner));
    }

    /**
     * Fetches the git blob ids of the skills, commands and agents at the baseline's commit: the files that may grant
     * themselves tools and hooks. A tree GitHub cuts short trusts none of them.
     */
    private function fillSkills(Thread $owner): void
    {
        if ($owner->settings_baseline_skills !== null) {
            return;
        }

        $repository = self::gitHubRepository($owner);
        $commit = $owner->settings_baseline_commit;
        $blobs = $repository === null || $commit === null ? [] : $this->github->listTreeBlobs((int) config('yak.channels.github.installation_id'), (string) $repository->github_full_name, $commit) ?? [];
        // A skills folder may be a link to one elsewhere in the repository.
        $skills = array_filter($blobs, fn (int|string $path): bool => preg_match('#(^|/)((skills|commands|agents)/.+\.md|SKILL\.md)$#i', (string) $path) === 1, ARRAY_FILTER_USE_KEY);

        // A reset may have stored another baseline while GitHub answered.
        $isStored = Thread::query()->withoutGlobalScopes()->whereKey($owner->id)->where('settings_baseline_commit', $commit)->update(['settings_baseline_skills' => json_encode(array_values(array_unique($skills)))]) > 0;

        if ($isStored) {
            // The start line is built from this same model.
            $owner->forceFill(['settings_baseline_skills' => array_values(array_unique($skills))])->syncOriginalAttribute('settings_baseline_skills');
        }
    }

    /**
     * The blob ids of the skills, commands and agents a session of this thread may start with the tools and hooks they
     * grant themselves.
     *
     * @return list<string>
     */
    public static function trustedSkills(Thread $thread): array
    {
        return self::owner($thread)->settings_baseline_skills ?? [];
    }

    /** The thread's repository, or null when it has none on GitHub: no repository, the workspace, or one whose `owner/name` Yak does not know. */
    private static function gitHubRepository(Thread $thread): ?Repository
    {
        $repository = $thread->hasRepository() ? Repository::query()->where('slug', $thread->repo)->first() : null;

        return $repository === null || $repository->slug === Repository::WORKSPACE_SLUG || ! str_contains($repository->github_full_name, '/') ? null : $repository;
    }

    /** Fetches the content of a baseline kept as a hash alone, from the commit it came from. */
    private function fillContent(Thread $owner): void
    {
        $hash = $owner->settings_baseline['project'] ?? self::ABSENT;
        $repository = self::gitHubRepository($owner);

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
            'settings_baseline_skills' => null,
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
     * @return 'put_back'|'too_large'|'other_file'|'unreadable'|'turns_auto_mode_off'|'turns_hooks_off'|'baseline_unknown'|null
     */
    public static function acceptBlockedReason(Thread $owner): ?string
    {
        $stop = $owner->settings_stop;

        return match (true) {
            $stop === null => null,
            self::isPutBack($owner) => 'put_back',
            $stop['isTooLarge'] => 'too_large',
            ! self::isProjectFile($stop['file']) => 'other_file',
            // Yak hides a secret in what a runner sends, so a person would not see all of the file.
            $stop['isRedacted'] ?? false => 'baseline_unknown',
            self::stopHash($stop) === null, self::parse($stop['content']) === null => 'unreadable',
            self::turnsAutoModeOff($stop['content'], self::comparedContent($owner)) => 'turns_auto_mode_off',
            self::turnsHooksOff($stop['content']) => 'turns_hooks_off',
            ! self::knowsComparedContent($owner) => 'baseline_unknown',
            self::parse(self::comparedContent($owner)) === null => 'unreadable',
            default => null,
        };
    }

    /**
     * Whether the stopped file was already back when the settings check read it. Claude may still use the changed version,
     * and nobody knows what it held.
     */
    private static function isPutBack(Thread $owner): bool
    {
        $stop = $owner->settings_stop;

        return match (true) {
            $stop === null => false,
            $stop['file'] === null => true,
            self::isProjectFile($stop['file']) => self::stopHash($stop) !== null && self::stopHash($stop) === ($owner->settings_accepted['project'] ?? $owner->settings_baseline['project'] ?? null),
            default => $stop['isAbsent'],
        };
    }

    public static function acceptBlockedMessage(string $reason): string
    {
        return match ($reason) {
            'put_back' => 'The file was changed and put back, so there is nothing to accept.',
            'too_large' => 'The changed file is too large to show, so it cannot be accepted.',
            'other_file' => 'Only a change to .claude/settings.json can be accepted.',
            'turns_auto_mode_off' => 'This change turns auto mode off, so it cannot be accepted.',
            'turns_hooks_off' => 'This change turns hooks off, so it cannot be accepted.',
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

    /**
     * Whether a changed settings file turns auto mode off or sets another default mode than the file it is compared with.
     * The default mode of the default branch's own file has no effect: the runner pins auto mode over it. A file nobody can
     * parse counts too.
     */
    public static function turnsAutoModeOff(?string $content, ?string $compared): bool
    {
        $settings = self::parse($content);

        if ($settings === null) {
            return true;
        }

        $permissions = is_array($settings['permissions'] ?? null) ? $settings['permissions'] : [];
        $defaultMode = $permissions['defaultMode'] ?? null;
        $comparedPermissions = self::parse($compared)['permissions'] ?? null;

        return array_key_exists('disableAutoMode', $settings) || array_key_exists('disableAutoMode', $permissions)
            || ($defaultMode !== null && $defaultMode !== 'auto' && $defaultMode !== (is_array($comparedPermissions) ? $comparedPermissions['defaultMode'] ?? null : null));
    }

    /** Whether a settings file's content turns hooks off, and with them the settings checks of the runner. */
    private static function turnsHooksOff(?string $content): bool
    {
        return (self::parse($content)['disableAllHooks'] ?? false) !== false;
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
            'isRedacted' => ($line['isRedacted'] ?? false) === true,
            'toolUseId' => is_string($line['toolUseId'] ?? null) ? $line['toolUseId'] : null,
            'stepLabel' => self::stepLabel($thread, $line['toolUseId'] ?? null),
            'isChangedInSession' => ($line['setting'] ?? null) !== self::DIFFERS_AT_START,
            'threadId' => $thread->id,
            'at' => now()->toIso8601String(),
            'inspection' => null,
        ]])->save();

        return true;
    }

    /** The step as a card in another thread names it, such as “Edit .claude/settings.json”, or null when its call is not stored. */
    private static function stepLabel(Thread $thread, mixed $toolUseId): ?string
    {
        if (! is_string($toolUseId)) {
            return null;
        }

        $events = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'entry')->where('payload', 'like', "%{$toolUseId}%")->latest('sequence')->limit(5)->get();
        $step = $events->flatMap(fn (ThreadEvent $event): array => (array) ($event->payload['blocks'] ?? []))
            ->first(fn (mixed $block): bool => is_array($block) && ($block['type'] ?? null) === 'tool_use' && ($block['id'] ?? null) === $toolUseId);

        if ($step === null) {
            return null;
        }

        $name = (string) ($step['name'] ?? '');
        $subject = $step['input'][match ($name) {
            'Bash' => 'command',
            'Grep', 'Glob' => 'pattern',
            'WebFetch' => 'url',
            default => 'file_path',
        }] ?? null;

        return Str::limit(trim($name . ' ' . (is_string($subject) ? str_replace(ThreadCommands::WORKING_DIRECTORY . '/', '', $subject) : '')), 79, '…');
    }

    /**
     * The project settings file at the head of the repository's default branch, or null content when it has none. A
     * thread without a GitHub repository has no commit and no file. Throws when GitHub does not answer.
     *
     * @return array{commit: string|null, content: string|null}
     */
    public function defaultBranchFile(Thread $owner): array
    {
        if ($owner->hasRepository() && Repository::query()->where('slug', $owner->repo)->doesntExist()) {
            throw new RuntimeException("The settings baseline of thread {$owner->id} needs its repository {$owner->repo}.");
        }

        $repository = self::gitHubRepository($owner);

        if ($repository === null) {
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
     * Whether the thread's branch, as pushed to GitHub, commits a change to the project settings file: its file is neither
     * the default branch's of now nor the one the branch started from, so a branch that is only behind changes nothing.
     * A branch GitHub does not have (404) commits nothing of its own. Any other answer, an error or a timeout throws.
     *
     * @param  array{commit: string|null, content: string|null}  $default  the default branch's file, from {@see defaultBranchFile()}
     */
    public function branchChangesFile(Thread $thread, array $default): bool
    {
        $repository = self::gitHubRepository($thread);

        if ($repository === null || $thread->branch === null || $thread->branch === $repository->default_branch) {
            return false;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $slug = (string) $repository->github_full_name;
        $commit = $this->github->getBranchHeadShaOrFail($installationId, $slug, $thread->branch);

        if ($commit === null) {
            return false;
        }

        $content = $this->github->getFileContents($installationId, $slug, self::PROJECT_FILE, $commit);

        if ($content === $default['content']) {
            return false;
        }

        $mergeBase = $this->github->compareCommits($installationId, $slug, (string) $default['commit'], $commit)['merge_base_sha'];

        if ($mergeBase === '') {
            throw new RuntimeException("GitHub gave no merge base for {$slug}@{$thread->branch}.");
        }

        return $content !== $this->github->getFileContents($installationId, $slug, self::PROJECT_FILE, $mergeBase);
    }

    /**
     * The hash of each settings file the session reads, by path, or null while the owner has no baseline yet. A thread in
     * its parent's sandbox works on a commit of the parent, which holds the default branch's file or, once committed, the
     * change accepted on the parent, so either counts.
     *
     * @param  list<string>  $settingSources
     * @return array<string, string|list<string>>|null
     */
    public static function forStart(Thread $thread, string $workingDirectory, array $settingSources): ?array
    {
        $owner = self::owner($thread);
        $project = $owner->settings_accepted['project'] ?? $owner->settings_baseline['project'] ?? null;

        if ($project === null) {
            return null;
        }

        if ($owner->id !== $thread->id && $owner->settings_accepted !== null && isset($owner->settings_baseline['project'])) {
            $project = [$owner->settings_baseline['project'], $project];
        }

        $directory = rtrim($workingDirectory, '/') . '/.claude';

        return array_filter([
            rtrim($thread->claude_config_dir, '/') . '/settings.json' => in_array('user', $settingSources, true) ? self::ABSENT : null,
            "{$directory}/settings.json" => in_array('project', $settingSources, true) ? $project : null,
            "{$directory}/settings.local.json" => in_array('local', $settingSources, true) ? self::ABSENT : null,
            ...array_fill_keys(self::MANAGED_FILES, self::ABSENT),
        ], fn (string|array|null $state): bool => $state !== null);
    }
}
