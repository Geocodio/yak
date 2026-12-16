<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\GitHubAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\User;

/**
 * The smaller pull request actions, as the person who clicked: convert to draft, mark ready for review,
 * update the branch and request a review. The run ends `done` with `{outcome: 'done'|'refused'|'needs_token', reason: ?string}`.
 */
class ChangePullRequestJob extends ThreadActionJob
{
    public const ACTIONS = ['draft', 'ready', 'update-branch', 'request-review'];

    /**
     * @param  'draft'|'ready'|'update-branch'|'request-review'  $action
     * @param  list<string>  $reviewers  GitHub logins, for `request-review`
     */
    public function __construct(int $actionRunId, public readonly string $action, public readonly int $userId, public readonly int $rowId, public readonly ?string $expectedHeadSha = null, public readonly array $reviewers = [])
    {
        parent::__construct($actionRunId);
    }

    public static function kindFor(string $action, int $rowId): string
    {
        return "pull-request.{$action}:{$rowId}";
    }

    protected function failureMessage(): string
    {
        return 'Yak could not change the pull request. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $user = User::query()->findOrFail($this->userId);
        $row = ThreadRepository::query()->findOrFail($this->rowId);
        $repoName = Repository::githubNameFor($row->repo);
        $number = (int) $row->pull_request_number;
        $github = app(GitHubAsPerson::class);

        $run->heartbeat('Asking GitHub');

        try {
            $outcome = match ($this->action) {
                'draft', 'ready' => $this->setDraft($github, $user, $repoName, $number),
                'update-branch' => $github->updateBranch($user, $repoName, $number, (string) $this->expectedHeadSha),
                default => $github->requestReviewers($user, $repoName, $number, $this->reviewers),
            };
        } catch (GitHubNeedsToken) {
            $run->succeed(['outcome' => 'needs_token', 'reason' => null]);

            return;
        } catch (GitHubRequestFailed $failure) {
            $run->succeed(['outcome' => 'refused', 'reason' => $failure->getMessage()]);

            return;
        }

        if ($outcome['ok']) {
            RefreshPullRequestMergeabilityJob::dispatch($repoName, $number);
        }

        $run->succeed(['outcome' => $outcome['ok'] ? 'done' : 'refused', 'reason' => $outcome['ok'] ? null : ($outcome['message'] ?? 'GitHub refused.')]);
    }

    /**
     * @return array{ok: bool, status: int, message: string|null}
     */
    private function setDraft(GitHubAsPerson $github, User $user, string $repoName, int $number): array
    {
        $state = $github->pullRequest($user, $repoName, $number);

        if ($state === null) {
            return ['ok' => false, 'status' => 404, 'message' => 'GitHub cannot find this pull request.'];
        }

        $wantsDraft = $this->action === 'draft';

        // Already as asked: nothing to send.
        return $state['isDraft'] === $wantsDraft ? ['ok' => true, 'status' => 200, 'message' => null] : $github->setDraft($user, $state['nodeId'], $wantsDraft);
    }
}
