<?php

namespace App\Services\Automations\Events;

use App\Channels\GitHub\AllowedPeople;
use App\Channels\GitHub\FollowUpCommentParser;
use App\Enums\AutomationEventKind;
use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Services\Automations\AutomationEvents;
use Illuminate\Http\Request;

/**
 * Turns what GitHub sends into events for automations. It reads the payload only: no call to GitHub, so a webhook
 * can use it. A pull request's changed files are not in the payload, so a `paths` filter on them waits for a job.
 *
 * Subscriptions the GitHub App needs: Pull requests, Pull request review, Push, Workflow jobs (all received today),
 * and Issues and Release (new: an admin must tick them in the app's event list).
 */
class GitHubEventSource
{
    public function __construct(
        private readonly AutomationEvents $events,
        private readonly EventOrigin $origin,
    ) {}

    public function fromWebhook(Request $request, string $event): void
    {
        $action = (string) $request->input('action');
        $repository = $this->repositoryOf($request);

        if ($repository === null) {
            return;
        }

        match ($event) {
            'pull_request' => $this->pullRequest($request, $action, $repository),
            'pull_request_review' => $action === 'submitted' ? $this->review($request, $repository) : null,
            'push' => $this->push($request, $repository),
            'issues' => $this->issue($request, $action, $repository),
            'release' => $action === 'published' ? $this->release($request, $repository) : null,
            default => null,
        };
    }

    /**
     * A failure of a job on the default branch. The job id makes a repeat of the delivery the same event.
     */
    public function ciFailed(Repository $repository, CiJobFailure $failure): void
    {
        if ($failure->branch !== $repository->default_branch) {
            return;
        }

        $this->events->record(AutomationEventKind::CiFailedDefaultBranch, $repository->slug, [
            'workflow' => $failure->workflow_name,
            'job' => $failure->job_name,
            'failed_step' => $failure->failed_step,
            'branch' => $failure->branch,
            'sha' => $failure->head_sha,
            'url' => $failure->job_url,
            'author' => $failure->actor_login,
        ], "job:{$failure->job_id}");
    }

    /**
     * A job on the default branch that failed before and passes now.
     */
    public function ciRecovered(Repository $repository, string $workflowName, string $jobName, string $sha, string $jobUrl, string $runId): void
    {
        $this->events->record(AutomationEventKind::CiRecoveredDefaultBranch, $repository->slug, [
            'workflow' => $workflowName,
            'job' => $jobName,
            'branch' => $repository->default_branch,
            'sha' => $sha,
            'url' => $jobUrl,
        ], "recovered:{$runId}:{$jobName}");
    }

    private function pullRequest(Request $request, string $action, Repository $repository): void
    {
        $kind = match (true) {
            $action === 'opened' => AutomationEventKind::PullRequestOpened,
            $action === 'closed' && (bool) $request->input('pull_request.merged') => AutomationEventKind::PullRequestMerged,
            $action === 'closed' => AutomationEventKind::PullRequestClosedUnmerged,
            default => null,
        };

        if ($kind === null || ! $this->isTrusted($repository, $request->input('pull_request.author_association'))) {
            return;
        }

        $url = (string) $request->input('pull_request.html_url', '');
        [$originId, $depth, $chain] = $this->origin->forPullRequest($url);

        $this->events->record($kind, $repository->slug, [
            ...$this->pullRequestFacts($request),
            'merged' => (bool) $request->input('pull_request.merged'),
            'merged_at' => $request->input('pull_request.merged_at'),
        ], $url, $originId, $depth, originChain: $chain);
    }

    private function review(Request $request, Repository $repository): void
    {
        if (! $this->isTrusted($repository, $request->input('pull_request.author_association'), $request->input('review.author_association'))) {
            return;
        }

        $url = (string) $request->input('pull_request.html_url', '');
        $state = strtolower((string) $request->input('review.state'));
        $payload = [
            ...$this->pullRequestFacts($request),
            'reviewer' => (string) $request->input('review.user.login', ''),
            'state' => $state,
            'body' => (string) $request->input('review.body', ''),
        ];
        [$originId, $depth, $chain] = $this->origin->forPullRequest($url);
        $key = 'review:' . $request->input('review.id', $url);

        $this->events->record(AutomationEventKind::PullRequestReviewSubmitted, $repository->slug, $payload, $key, $originId, $depth, originChain: $chain);

        if ($state === 'changes_requested') {
            $this->events->record(AutomationEventKind::PullRequestChangesRequested, $repository->slug, $payload, $key, $originId, $depth, originChain: $chain);
        }
    }

    private function push(Request $request, Repository $repository): void
    {
        if ($request->input('ref') !== "refs/heads/{$repository->default_branch}" || (bool) $request->input('deleted')) {
            return;
        }

        $commits = (array) $request->input('commits', []);
        $paths = collect($commits)->flatMap(fn (mixed $commit): array => [...(array) data_get($commit, 'added', []), ...(array) data_get($commit, 'modified', []), ...(array) data_get($commit, 'removed', [])])->unique()->values()->take(300)->all();

        $this->events->record(AutomationEventKind::PushDefaultBranch, $repository->slug, [
            'branch' => $repository->default_branch,
            'sha' => (string) $request->input('after', ''),
            'before' => (string) $request->input('before', ''),
            'author' => (string) $request->input('pusher.name', ''),
            'message' => (string) $request->input('head_commit.message', ''),
            'commit_count' => count($commits),
            'paths' => $paths,
        ], (string) $request->input('after', ''));
    }

    /** Whether nobody knows yet if the author of a new issue that asks Yak itself may do that. */
    public function mustAskGitHub(Request $request): bool
    {
        return $this->isNewIssueForYak($request)
            && app(AllowedPeople::class)->knownToPermit((string) $request->input('repository.full_name', ''), (array) $request->input('issue.user', [])) === null;
    }

    private function isNewIssueForYak(Request $request): bool
    {
        return $request->input('action') === 'opened' && app(FollowUpCommentParser::class)->parse((string) $request->input('issue.body', '')) !== null;
    }

    private function issue(Request $request, string $action, Repository $repository): void
    {
        $kind = match ($action) {
            'opened' => AutomationEventKind::IssueOpened,
            'labeled' => AutomationEventKind::IssueLabeled,
            default => null,
        };

        if ($kind === null || ! $this->isTrusted($repository, $request->input('issue.author_association'))) {
            return;
        }

        // A new issue that asks Yak itself starts its own work, so an automation does not start on it as well.
        if ($this->isNewIssueForYak($request)
            && app(AllowedPeople::class)->permits((string) $request->input('repository.full_name', ''), (array) $request->input('issue.user', []))) {
            return;
        }

        $this->events->record($kind, $repository->slug, [
            'number' => (int) $request->input('issue.number'),
            'title' => (string) $request->input('issue.title', ''),
            'url' => (string) $request->input('issue.html_url', ''),
            'author' => (string) $request->input('issue.user.login', ''),
            'labels' => $this->names((array) $request->input('issue.labels', [])),
            'label' => (string) $request->input('label.name', ''),
            'body' => (string) $request->input('issue.body', ''),
        ], $kind === AutomationEventKind::IssueOpened ? 'issue:' . $request->input('issue.id') : 'delivery:' . $request->header('X-GitHub-Delivery', (string) $request->input('issue.id') . $request->input('label.name')));
    }

    private function release(Request $request, Repository $repository): void
    {
        $this->events->record(AutomationEventKind::ReleasePublished, $repository->slug, [
            'tag' => (string) $request->input('release.tag_name', ''),
            'title' => (string) $request->input('release.name', ''),
            'url' => (string) $request->input('release.html_url', ''),
            'author' => (string) $request->input('release.author.login', ''),
            'is_prerelease' => (bool) $request->input('release.prerelease'),
            'body' => (string) $request->input('release.body', ''),
        ], 'release:' . $request->input('release.id', $request->input('release.tag_name')));
    }

    /**
     * In a public repository anybody can write an issue, a pull request or a review, and the text goes to an agent. Only
     * the owner, members and collaborators are taken in. A private repository has no such outsiders.
     */
    private function isTrusted(Repository $repository, mixed ...$associations): bool
    {
        if (! $repository->isPublicOnGitHub()) {
            return true;
        }

        foreach ($associations as $association) {
            if (! in_array($association, ['OWNER', 'MEMBER', 'COLLABORATOR'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function pullRequestFacts(Request $request): array
    {
        return [
            'number' => (int) $request->input('pull_request.number'),
            'title' => (string) $request->input('pull_request.title', ''),
            'url' => (string) $request->input('pull_request.html_url', ''),
            'author' => (string) $request->input('pull_request.user.login', ''),
            'base' => (string) $request->input('pull_request.base.ref', ''),
            'head' => (string) $request->input('pull_request.head.ref', ''),
            'labels' => $this->names((array) $request->input('pull_request.labels', [])),
        ];
    }

    /**
     * @param  array<mixed>  $labels
     * @return list<string>
     */
    private function names(array $labels): array
    {
        return array_values(array_map(strval(...), array_filter(array_column($labels, 'name'), is_string(...))));
    }

    private function repositoryOf(Request $request): ?Repository
    {
        return Repository::resolveFromGitHub($request->input('repository.id') !== null ? (int) $request->input('repository.id') : null, (string) $request->input('repository.full_name'));
    }
}
