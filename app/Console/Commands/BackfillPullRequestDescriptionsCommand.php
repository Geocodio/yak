<?php

namespace App\Console\Commands;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Jobs\BackfillPullRequestDescriptionJob;
use App\Jobs\BackfillPullRequestDescriptionsJob;
use App\Models\Repository;
use App\Services\PullRequestDescription\LegacyBody;
use App\Services\PullRequestDescription\OwnedPullRequest;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:backfill-pr-descriptions {--repo= : Only this repository slug} {--pr= : Only this pull request number (needs --repo)} {--dry-run : List what would be rebuilt without writing anything}')]
#[Description('Rebuild the description of open pull requests Yak opened before the structured description')]
class BackfillPullRequestDescriptionsCommand extends Command
{
    public function handle(GitHubAppService $github): int
    {
        $repoSlug = $this->option('repo') !== null ? (string) $this->option('repo') : null;
        $prNumber = $this->option('pr') !== null ? (int) $this->option('pr') : null;

        if ($prNumber !== null && $repoSlug === null) {
            $this->components->error('--pr needs --repo.');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            return $this->listWhatWouldChange($github, $repoSlug, $prNumber);
        }

        if ($prNumber !== null) {
            BackfillPullRequestDescriptionJob::dispatch((string) $repoSlug, $prNumber);
            $this->line("{$repoSlug}#{$prNumber}: queued");

            return self::SUCCESS;
        }

        BackfillPullRequestDescriptionsJob::dispatch($repoSlug);
        $this->line('Queued the backfill' . ($repoSlug === null ? '.' : " for {$repoSlug}."));

        return self::SUCCESS;
    }

    private function listWhatWouldChange(GitHubAppService $github, ?string $repoSlug, ?int $prNumber): int
    {
        $pullRequests = $prNumber !== null
            ? [['repo' => (string) $repoSlug, 'number' => $prNumber]]
            : BackfillPullRequestDescriptionsJob::openPullRequests($repoSlug);
        $counts = ['rebuild' => 0, 'new' => 0, 'closed' => 0];

        foreach ($pullRequests as $pullRequest) {
            $label = "{$pullRequest['repo']}#{$pullRequest['number']}";
            $repository = Repository::where('slug', $pullRequest['repo'])->first();

            if ($repository === null || OwnedPullRequest::find($pullRequest['repo'], $pullRequest['number']) === null) {
                $this->line("{$label}: not a Yak pull request");

                continue;
            }

            $live = $github->getPullRequest((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $pullRequest['number']);

            [$kind, $text] = match (true) {
                ($live['state'] ?? null) !== 'open' => ['closed', 'closed'],
                LegacyBody::parse((string) ($live['body'] ?? ''))->isNewShape => ['new', 'already new'],
                default => ['rebuild', 'would rebuild'],
            };

            $counts[$kind]++;
            $this->line("{$label}: {$text}");
        }

        $this->line("{$counts['rebuild']} to rebuild, {$counts['new']} already new, {$counts['closed']} closed");

        return self::SUCCESS;
    }
}
