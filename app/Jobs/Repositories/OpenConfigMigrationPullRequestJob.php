<?php

namespace App\Jobs\Repositories;

use App\Actions\OpenConfigMigrationPullRequest;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryRemoteReads;

/**
 * Opens the pull request that moves a repository's settings into `.yak/`.
 */
class OpenConfigMigrationPullRequestJob extends RepositoryActionJob
{
    public const KIND = 'migrate-config';

    protected function perform(ActionRun $run, Repository $repository): array
    {
        $run->heartbeat('Writing .yak/config.yml on a new branch');

        $pullRequest = app(OpenConfigMigrationPullRequest::class)->handle($repository);

        RemoteRead::invalidate(RepositoryRemoteReads::key($repository, 'concerns-pr'));
        RemoteRead::invalidate(RepositoryRemoteReads::key($repository, 'yak-config'));

        return ['number' => $pullRequest['number'], 'url' => $pullRequest['url'], 'created' => $pullRequest['created']];
    }
}
