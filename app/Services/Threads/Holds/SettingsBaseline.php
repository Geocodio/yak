<?php

namespace App\Services\Threads\Holds;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\Thread;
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
            return;
        }

        $repository = $owner->hasRepository() ? Repository::query()->where('slug', $owner->repo)->first() : null;

        if ($owner->hasRepository() && $repository === null) {
            throw new RuntimeException("The settings baseline of thread {$owner->id} needs its repository {$owner->repo}.");
        }

        if ($repository === null || $repository->slug === Repository::WORKSPACE_SLUG) {
            $owner->forceFill(['settings_baseline' => ['project' => self::ABSENT], 'settings_baseline_commit' => null])->save();

            return;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $slug = (string) $repository->github_full_name;
        // Only the default branch counts: anyone who can push a branch (a contributor, an earlier session) controls its file.
        $branch = (string) $repository->default_branch;
        $commit = $this->github->getBranchHeadSha($installationId, $slug, $branch) ?? throw new RuntimeException("GitHub gave no commit for {$slug}@{$branch}.");
        $content = $this->github->getFileContents($installationId, $slug, '.claude/settings.json', $commit);

        $owner->forceFill([
            'settings_baseline' => ['project' => $content === null ? self::ABSENT : hash('sha256', $content)],
            'settings_baseline_commit' => $commit,
        ])->save();
    }

    /**
     * The hash of each settings file the session reads, by path, or null while the owner has no baseline yet.
     *
     * @param  list<string>  $settingSources
     * @return array<string, string>|null
     */
    public static function forStart(Thread $thread, string $workingDirectory, array $settingSources): ?array
    {
        $project = self::owner($thread)->settings_baseline['project'] ?? null;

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
