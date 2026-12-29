<?php

namespace App\Jobs\Reviews;

use App\Channels\GitHub\GitHubAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Adds one comment to the person's pending review on GitHub, which only they see until they send it. */
class AddReviewCommentJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(
        public readonly int $runId,
        public readonly int $personId,
        public readonly int $repositoryId,
        public readonly int $number,
        public readonly string $place,
        public readonly ?string $quote,
        public readonly string $body,
    ) {}

    public function handle(GitHubAsPerson $github): void
    {
        $run = ActionRun::query()->find($this->runId);
        $person = User::query()->find($this->personId);
        $repository = Repository::query()->withoutVisibilityScope()->find($this->repositoryId);

        if ($run === null || $person === null || $repository === null) {
            return;
        }

        // One comment of a person on a pull request at a time: a comment without a line rewrites the text of the review.
        Cache::lock("review-comment:{$person->id}:{$repository->id}:{$this->number}", $this->timeout)->block(60, fn () => $this->add($github, $run, $person, $repository));
    }

    private function add(GitHubAsPerson $github, ActionRun $run, User $person, Repository $repository): void
    {
        // A run that ended, or that the page shows as failed, is not posted: the person adds it again.
        if ($run->refresh()->status !== 'pending' || $run->isStale()) {
            return;
        }

        $run->heartbeat();
        $line = preg_match('/^code:(.+):([A-Za-z]+):(\d+)$/', $this->place, $matches) === 1
            ? ['path' => $matches[1], 'side' => in_array(strtoupper($matches[2]), ['LEFT', 'OLD'], true) ? 'LEFT' : 'RIGHT', 'line' => (int) $matches[3]]
            : null;
        // Only a line of the diff can hold a comment. Elsewhere it goes into the text of the review, with the words it is about.
        $body = $line !== null || $this->quote === null ? $this->body : '> ' . str_replace("\n", "\n> ", $this->quote) . "\n\n{$this->body}";

        try {
            $refusal = $github->addPendingComment($person, Repository::githubNameFor($repository->slug), $this->number, $line, $body);
        } catch (GitHubNeedsToken) {
            $refusal = 'Connect your GitHub account in Settings, then add it again.';
        }

        $refusal === null ? $run->succeed() : $run->fail($refusal);
    }

    public function failed(?Throwable $exception): void
    {
        ActionRun::query()->find($this->runId)?->fail('Yak could not add the comment. Try again.');
    }
}
