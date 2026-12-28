<?php

namespace App\Jobs\Repositories;

use App\Channels\GitHub\AppService;
use App\Exceptions\RepositoryActionRefused;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\ReviewTuningSuggestion;
use App\Models\User;
use App\Services\ConfigPullRequests;
use App\Services\RepositoryConfigParser;
use App\Services\ReviewTuning\ReviewTuningSuggestions;
use App\Services\YakConfigFiles;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Str;

/**
 * Opens the pull request that adds the rule of a review tuning suggestion for one repository to its `.yak/AGENTS.md`,
 * which every review of that repository reads, or takes out the rule that the suggestion undoes. While that pull request
 * is open, the next change is a commit on top of it.
 */
class OpenReviewRulePullRequestJob extends RepositoryActionJob
{
    public const BRANCH = 'yak/review-rules';

    private const FILE = '.yak/AGENTS.md';

    private const TITLE = 'Change the rules for Yak reviews';

    /** Each wait for another rule of the repository counts as a try. `handle()` catches what goes wrong, so nothing else is tried again. */
    public int $tries = 60;

    public function __construct(int $actionRunId, public readonly int $suggestionId, public readonly int $userId)
    {
        parent::__construct($actionRunId);
    }

    public static function kindFor(ReviewTuningSuggestion $suggestion): string
    {
        return "tune-rule:{$suggestion->id}";
    }

    /**
     * Two rules for one repository share a branch, so the second goes back to the queue and builds on the first later.
     * The worker is free in the meantime.
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        $run = ActionRun::query()->find($this->actionRunId);
        // A run that waits is not a run that stopped.
        $run?->heartbeat();

        return [(new WithoutOverlapping("review-rules:{$run?->subject_id}"))->releaseAfter(3)->expireAfter($this->timeout)];
    }

    protected function perform(ActionRun $run, Repository $repository): array
    {
        $suggestion = ReviewTuningSuggestion::query()->findOrFail($this->suggestionId);
        $suggestions = app(ReviewTuningSuggestions::class);
        $undoneRule = $suggestions->undoneRule($suggestion);
        $rule = $undoneRule ?? $suggestions->repositoryRule($suggestion);
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($suggestion->state !== 'new' || $rule === null) {
            throw new RepositoryActionRefused('This suggestion was already answered.');
        }

        if ($installationId === 0) {
            throw new RepositoryActionRefused('Connect the GitHub App first.');
        }

        $run->heartbeat('Writing ' . self::FILE . ' on a branch');
        $github = app(AppService::class);
        $slug = $repository->github_full_name;
        $existing = $github->findOpenPullRequestForBranchOrFail($installationId, $slug, self::BRANCH);
        // The file replaces the instructions saved in Yak, so a new file starts with them.
        $file = $github->getFileContents($installationId, $slug, self::FILE, $existing === null ? $repository->default_branch : self::BRANCH);
        $current = $file ?? (string) $repository->agent_instructions;
        // A try that failed halfway may have written the rule already.
        $content = match (true) {
            str_contains($current, $rule) === ($undoneRule === null) => $current,
            $undoneRule === null => app(YakConfigFiles::class)->withReviewRule($current, $rule),
            default => app(YakConfigFiles::class)->withoutReviewRule($current, $rule),
        };

        // Someone changed the text after the rule's bold title, so the rule still applies and Yak cannot tell where it ends.
        if ($undoneRule !== null && str_contains($content, Str::before($rule, '.** ') . '.**')) {
            throw new RepositoryActionRefused('Someone edited this rule in ' . self::FILE . '. Remove it there by hand, then try again.');
        }

        if (app(RepositoryConfigParser::class)->parse('AGENTS.md', $content)['errors'] !== []) {
            throw new RepositoryActionRefused('With this rule, ' . self::FILE . ' is longer than Yak reads (10,000 characters). Shorten the file first.');
        }

        $reason = ($undoneRule === null ? $rule : "**Removed:**\n\n{$rule}") . "\n\n{$suggestion->why}";

        if ($undoneRule === null && $file === null && trim($current) !== '') {
            $reason .= "\n\n**Also in this change:** " . self::FILE . ' is new and replaces the agent instructions saved in Yak for this repository, so it starts with a copy of them. Check that they may be read by everyone who can see this repository.';
        }

        if ($existing === null && $content === $current) {
            // The file on the default branch reads as the suggestion wants already.
            $suggestions->markApplied($suggestion, User::query()->findOrFail($this->userId));

            return [];
        }

        if ($existing === null) {
            $pullRequest = app(ConfigPullRequests::class)->open(
                $repository,
                self::BRANCH,
                [self::FILE => $content],
                self::TITLE,
                "Yak's weekly check of its pull request reviews suggests this change to the rules for reviews of this repository.\n\n{$reason}",
                self::TITLE,
            );
        } else {
            $body = (string) ($existing['body'] ?? '');

            if ($content !== $current) {
                $github->createBranchWithFiles($installationId, $slug, self::BRANCH, self::BRANCH, [self::FILE => $content], self::TITLE);
            }

            if (! str_contains($body, $reason)) {
                $github->updatePullRequest($installationId, $slug, (int) $existing['number'], ['body' => trim("{$body}\n\n{$reason}")]);
            }

            $pullRequest = ['number' => (int) $existing['number'], 'url' => (string) $existing['html_url'], 'created' => false];
        }

        $suggestions->markApplied($suggestion, User::query()->findOrFail($this->userId), $pullRequest['url']);

        return $pullRequest;
    }
}
