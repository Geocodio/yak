<?php

namespace App\Services\Threads\Holds;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\Thread;

/**
 * Where a settings change that stopped a thread comes from, read from GitHub: the default branch took it after the
 * session started ('main'), the thread's branch commits it ('branch'), or else the agent wrote it ('self'). Runs in a
 * job; throws when GitHub does not answer.
 */
class SettingsStopInspector
{
    public function __construct(private readonly AppService $github, private readonly SettingsBaseline $baseline) {}

    /**
     * Inspects the owner's stop and stores what it found on it.
     */
    public function inspect(Thread $owner): void
    {
        $stop = $owner->settings_stop;

        if ($stop === null) {
            return;
        }

        $inspection = $this->find($owner, $stop);
        $owner->refresh();

        if ($owner->settings_stop !== null && $owner->settings_stop['at'] === $stop['at']) {
            $owner->forceFill(['settings_stop' => [...$owner->settings_stop, 'inspection' => $inspection]])->save();
        }
    }

    /**
     * @param  array{file: string|null, content: string|null, isAbsent: bool}  $stop
     * @return array{variant: string, changedInCommit: array{sha: string, message: string, branch: string, url: string}|null, mainChangedIn: array{prNumber: int|null, title: string, mergedAt: string|null}|null}
     */
    private function find(Thread $owner, array $stop): array
    {
        $self = ['variant' => 'self', 'changedInCommit' => null, 'mainChangedIn' => null];
        $repository = $owner->hasRepository() ? Repository::query()->where('slug', $owner->repo)->first() : null;

        if ($repository === null || $repository->slug === Repository::WORKSPACE_SLUG || ! SettingsBaseline::isProjectFile($stop['file']) || ($stop['content'] === null && ! $stop['isAbsent'])) {
            return $self;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $slug = (string) $repository->github_full_name;
        $main = $this->baseline->defaultBranchFile($owner);

        // The checkout holds what the default branch holds now, not what it held when the session started.
        if (SettingsBaseline::hashOf($main['content']) !== ($owner->settings_baseline['project'] ?? null) && $main['content'] === $stop['content']) {
            $commit = $this->github->latestCommitForPath($installationId, $slug, SettingsBaseline::PROJECT_FILE, (string) $repository->default_branch);
            $pullRequest = $commit === null ? null : $this->github->findPullRequestForCommit($installationId, $slug, $commit['sha']);

            return [...$self, 'variant' => 'main', 'mainChangedIn' => [
                'prNumber' => $pullRequest['number'] ?? null,
                'title' => $pullRequest['title'] ?? $commit['message'] ?? '',
                'mergedAt' => $pullRequest['mergedAt'] ?? $commit['date'] ?? null,
            ]];
        }

        if ($owner->branch !== null && $this->baseline->branchChangesFile($owner, $main['content'])) {
            $commit = $this->github->latestCommitForPath($installationId, $slug, SettingsBaseline::PROJECT_FILE, $owner->branch);

            return [...$self, 'variant' => 'branch', 'changedInCommit' => $commit === null ? null : [
                'sha' => $commit['sha'],
                'message' => $commit['message'],
                'branch' => $owner->branch,
                'url' => "https://github.com/{$slug}/commit/{$commit['sha']}",
            ]];
        }

        return $self;
    }
}
