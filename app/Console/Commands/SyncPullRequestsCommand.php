<?php

namespace App\Console\Commands;

use App\Jobs\Reviews\SyncRepositoryPullRequestsJob;
use App\Models\Repository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:sync-pull-requests {--all : Read every repository again, also the ones read today}')]
#[Description('Read the open pull requests of repositories that Yak never read, or not for a day.')]
class SyncPullRequestsCommand extends Command
{
    public function handle(): int
    {
        if ((int) config('yak.channels.github.installation_id') === 0) {
            return self::SUCCESS;
        }

        $due = Repository::selectable()->withoutVisibilityScope()->where('is_workspace', false);

        if (! $this->option('all')) {
            $due->where(fn ($query) => $query->whereNull('pull_requests_synced_at')->orWhere('pull_requests_synced_at', '<', now()->subDay()));
        }

        $due->pluck('id')->each(fn (mixed $id) => SyncRepositoryPullRequestsJob::dispatch((int) $id));

        return self::SUCCESS;
    }
}
