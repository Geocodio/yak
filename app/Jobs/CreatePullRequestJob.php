<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Channels\GitHub\PullRequestAuthor;
use App\DataTransferObjects\AgentSummaryParts;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Exceptions\PullRequestHasNoChanges;
use App\Facades\Telemetry;
use App\Models\CoOwnerRequest;
use App\Models\PreviewRepair;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerGate;
use App\Services\PreviewRepair\PreviewFailureReporter;
use App\Services\PullRequestBodySections;
use App\Services\PullRequestBodyUpdater;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use App\Services\PullRequestTitle;
use App\Services\Push\PullRequestPush;
use App\Services\ResponsibleAssignee;
use App\Services\ReviewReplyPoster;
use App\Services\TaskLogger;
use App\Services\Threads\PullRequests\PullRequestOpening;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadPublishGuard;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class CreatePullRequestJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [1, 5, 10];

    public function __construct(
        public readonly YakTask $task,
        public readonly bool $isLargeChange = false,
        public readonly ?CoOwnerRequest $approvedRequest = null,
        public readonly bool $refreshOnly = false,
    ) {
        $this->onQueue('default');
    }

    public function failed(?\Throwable $e): void
    {
        // An empty branch is an expected end of a run, so it is no error to look into.
        Log::channel('yak')->log($e instanceof PullRequestHasNoChanges ? 'info' : 'error', self::class . ' failed', [
            'task_id' => $this->task->id,
            'error' => $e?->getMessage() ?? 'Job failed without exception',
            'exception_class' => $e !== null ? get_class($e) : null,
        ]);

        app(PullRequestOpening::class)->finish($this->task, $e ?? new \RuntimeException('Job failed without exception'));
    }

    public function handle(GitHubAppService $gitHub): void
    {
        ThreadPublishGuard::publish($this->task->thread, fn () => $this->open($gitHub));

        app(PullRequestOpening::class)->finish($this->task);
    }

    private function open(GitHubAppService $gitHub): void
    {
        $repository = Repository::where('slug', $this->task->repo)->firstOrFail();
        $installationId = (int) config('yak.channels.github.installation_id');

        // A follow-up pushes to an existing branch, so a PR already exists.
        // Detect it and post a summary comment instead of POSTing a new PR
        // (which GitHub rejects with 422).
        $existing = $gitHub->findOpenPullRequestForBranch($installationId, $repository->github_full_name, (string) $this->task->branch_name);

        // A new recording on a thread whose PR is open only swaps the screenshots in its body; it opens nothing and posts no comment.
        if ($this->refreshOnly) {
            if ($existing !== null && isset($existing['number'])) {
                $this->refreshOwnedSections($repository->github_full_name, (int) $existing['number'], includeDescription: false);
            }

            return;
        }

        if ($existing !== null && $this->approvedRequest !== null) {
            // The approval opens no second PR; the existing one gets the label and reviewer.
            if (! isset($existing['number'], $existing['html_url'])) {
                throw new \RuntimeException('GitHub returned an existing PR without expected fields.');
            }

            $this->task->update(['pr_url' => $existing['html_url'], 'pr_number' => $existing['number'], 'pr_opened_at' => $this->task->pr_opened_at ?? now()]);
            $this->syncPrimaryRow((int) $existing['number'], (string) $existing['html_url'], (string) ($existing['title'] ?? ''), (array) $existing, keepOpenedByYak: true);
            $this->markCoOwned($gitHub, $repository, $installationId, (int) $existing['number']);

            return;
        }

        if ($existing !== null) {
            if (! isset($existing['number'], $existing['html_url'])) {
                throw new \RuntimeException('GitHub returned an existing PR without expected fields.');
            }

            $this->task->update([
                'pr_url' => $existing['html_url'],
                'pr_number' => $existing['number'],
            ]);
            $this->syncPrimaryRow((int) $existing['number'], (string) $existing['html_url'], (string) ($existing['title'] ?? ''), (array) $existing, keepOpenedByYak: true);

            Telemetry::record('pr.updated', ['pr_number' => (int) $existing['number']], task: $this->task);

            $summary = $this->task->result_summary;
            // An empty list means the follow-up already posted its replies.
            $hasReplies = $this->task->review_replies !== null;

            app(ReviewReplyPoster::class)->post($this->task, $repository->github_full_name, (int) $existing['number']);

            // The replies just posted must not be re-posted if this job runs
            // again (ProcessCIResultJob can re-dispatch it), so clear them
            // once ReviewReplyPoster has had its turn.
            $this->task->update(['review_replies' => null]);

            // A comment goes out only when it says something: the run's
            // summary, or, for a run that pushed nothing and answered nowhere
            // else, that it made no changes. Pushed commits without a summary
            // already show on the PR, so they get no comment.
            $hasSummary = $summary !== null && trim($summary) !== '';
            $comment = match (true) {
                $this->task->pushed_nothing && $hasSummary => $summary,
                $this->task->pushed_nothing && ! $hasReplies => 'Done. I made no changes.',
                $hasSummary => ($this->task->parent_task_id === null && $this->task->buildsOnExistingBranch() ? 'Yak pushed changes to this pull request:' : 'Yak pushed changes addressing your feedback:') . "\n\n" . $summary,
                default => null,
            };

            if ($comment !== null) {
                $gitHub->commentOnPullRequest(
                    $installationId,
                    $repository->github_full_name,
                    (int) $existing['number'],
                    mb_convert_encoding($comment, 'UTF-8', 'UTF-8'),
                );
            }

            $this->refreshOwnedSections($repository->github_full_name, (int) $existing['number']);
            $this->dispatchDescriptionSync($repository, (int) $existing['number']);

            $this->bestEffort(function () use ($existing): void {
                if (CoOwnerRequest::where('root_task_id', $this->task->rootTask()->id)->where('status', CoOwnerRequestStatus::Approved)->exists()) {
                    PostScopeWideningCommentJob::dispatch($this->task, (int) $existing['number']);
                }
            });

            return;
        }

        // A risky change waits for a co-owner; the PR opens once one approves.
        if ($this->approvedRequest === null && app(CoOwnerGate::class)->hold($this->task, $repository) !== null) {
            return;
        }

        $title = mb_convert_encoding($this->buildPrTitle($gitHub, $repository, $installationId), 'UTF-8', 'UTF-8');
        $body = mb_convert_encoding(
            app(PullRequestBodyBuilder::class)->build($this->task, coOwnerName: $this->approvedRequest?->decidedBy?->name),
            'UTF-8',
            'UTF-8',
        );

        $prData = [
            'title' => $title,
            'head' => $this->task->branch_name,
            'base' => $repository->default_branch,
            'body' => $body,
        ];

        // An approval needs GitHub's status and message when the PR is refused.
        $person = PullRequestAuthor::forTask($this->task);
        ['pull' => $prResponse, 'asPerson' => $asPerson] = app(PullRequestAuthor::class)->open(
            $person,
            fn (?string $userToken): array => $this->approvedRequest !== null
                ? $gitHub->openPullRequest($installationId, $repository->github_full_name, $prData, $userToken)
                : $gitHub->createPullRequest($installationId, $repository->github_full_name, $prData, $userToken),
        );

        if (! isset($prResponse['number'], $prResponse['html_url'])) {
            $error = $prResponse['message'] ?? json_encode($prResponse);

            // GitHub answers "Validation Failed" with the field it refused; a refused head is a branch it does not have.
            if (in_array('head', array_column(array_filter((array) ($prResponse['errors'] ?? []), 'is_array'), 'field'), true)) {
                $error = "the branch {$this->task->branch_name} is not on GitHub, so Yak's commits were never pushed";
            }

            throw new \RuntimeException("GitHub PR creation failed: {$error}");
        }

        $prNumber = $prResponse['number'];
        $prUrl = $prResponse['html_url'];
        $openedAt = now();

        // The URL, number and opening time are saved at once, and the thread flag with them, so Yak's own pull request
        // is recognised before any further GitHub call and a screenshot link is served once the conversation has one.
        $this->task->update(['pr_url' => $prUrl, 'pr_number' => $prNumber, 'pr_opened_at' => $openedAt]);
        $this->syncPrimaryRow((int) $prNumber, (string) $prUrl, $title, (array) $prResponse);

        $this->bestEffort(fn () => app(PullRequestAuthor::class)->assignWhenOpenedByBot($gitHub, $person, $asPerson, $installationId, $repository->github_full_name, (int) $prNumber));

        $labels = ['yak'];
        if ($this->isLargeChange) {
            $labels[] = 'yak-large-change';
        }

        if ($this->approvedRequest !== null) {
            $labels[] = 'yak-co-owned';
        }

        // An approved PR is already open, so the follow-up calls are best effort.
        if ($this->approvedRequest !== null) {
            $this->bestEffort(fn () => $gitHub->addLabels($installationId, $repository->github_full_name, $prNumber, $labels));
            $this->bestEffort(fn () => app(ResponsibleAssignee::class)->assign($this->task, $repository, $installationId, (int) $prNumber));
            $this->bestEffort(fn () => $this->recordOpened($prNumber, $openedAt));
            $this->requestApproverReview($gitHub, $repository, $installationId, (int) $prNumber);
            $this->dispatchDescriptionSync($repository, (int) $prNumber);

            return;
        }

        $gitHub->addLabels($installationId, $repository->github_full_name, $prNumber, $labels);
        $this->bestEffort(fn () => app(ResponsibleAssignee::class)->assign($this->task, $repository, $installationId, (int) $prNumber));

        $this->recordOpened($prNumber, $openedAt);
        $this->dispatchDescriptionSync($repository, (int) $prNumber);
    }

    /**
     * Fills in the risk and changes sections for the PR's current head. A failure here never fails the job.
     */
    private function dispatchDescriptionSync(Repository $repository, int $prNumber): void
    {
        $this->bestEffort(fn () => SyncPullRequestDescriptionJob::dispatch($repository->slug, $prNumber));
    }

    /**
     * A thread's primary repo row mirrors the task chain's pull request.
     */
    /**
     * @param  array<string, mixed>  $pullRequest
     */
    private function syncPrimaryRow(int $number, string $url, string $title, array $pullRequest, bool $keepOpenedByYak = false): void
    {
        if ($this->task->thread_id === null) {
            return;
        }

        $row = ThreadRepository::query()
            ->where('thread_id', $this->task->thread_id)
            ->where('role', RepositoryRole::Primary->value)
            ->first();

        if ($row !== null) {
            // A row that already records this pull request keeps who opened it: a person's linked pull request stays theirs.
            $wasLinkedByPerson = $keepOpenedByYak && $row->pull_request_url === $url && ! $row->pull_request_opened_by_yak;

            if ($wasLinkedByPerson) {
                app(ThreadPullRequestSync::class)->recordLinked($row, $pullRequest + ['number' => $number, 'html_url' => $url, 'title' => $title !== '' ? $title : (string) $row->pull_request_title]);

                return;
            }

            app(ThreadPullRequestSync::class)->recordOpened($row, $number, $url, $title !== '' ? $title : (string) $row->pull_request_title, $pullRequest);
        }
    }

    private function recordOpened(mixed $prNumber, CarbonInterface $openedAt): void
    {
        app(PullRequestPush::class)->opened($this->task);

        $this->announcePreviewRepair();

        // Request-to-PR is the headline delivery latency on the Analytics page.
        Telemetry::record('pr.opened', [
            'pr_number' => (int) $prNumber,
            'large_change' => $this->isLargeChange,
            'attempts' => (int) $this->task->attempts,
        ], task: $this->task, durationMs: $this->task->created_at !== null
            ? max(0, $openedAt->getTimestampMs() - $this->task->created_at->getTimestampMs())
            : null);
    }

    /**
     * A preview repair's pull request now exists, so the people whose
     * previews it fixes can be told about it.
     */
    private function announcePreviewRepair(): void
    {
        if ($this->task->source !== PreviewFailureReporter::SOURCE) {
            return;
        }

        $previewRepairId = PreviewRepair::query()->where('yak_task_id', $this->task->id)->value('id');

        if ($previewRepairId !== null) {
            SendPreviewRepairMessagesJob::dispatch((int) $previewRepairId, 'repair_opened');
        }
    }

    private function bestEffort(\Closure $call): void
    {
        try {
            $call();
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('CreatePullRequestJob: a step after opening the PR failed', ['task_id' => $this->task->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Label the PR and ask the approver to review it. Both are best effort:
     * the PR already exists, so a failure is logged and never thrown.
     */
    private function markCoOwned(GitHubAppService $gitHub, Repository $repository, int $installationId, int $prNumber): void
    {
        $this->bestEffort(fn () => $gitHub->addLabels($installationId, $repository->github_full_name, $prNumber, ['yak-co-owned']));

        $this->requestApproverReview($gitHub, $repository, $installationId, $prNumber);
    }

    private function requestApproverReview(GitHubAppService $gitHub, Repository $repository, int $installationId, int $prNumber): void
    {
        $login = $this->approvedRequest?->decidedBy?->github_login;

        if ($login === null || $login === '') {
            return;
        }

        try {
            $gitHub->requestReviewers($installationId, $repository->github_full_name, $prNumber, [$login]);
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('CreatePullRequestJob: failed to request the approver as reviewer', ['task_id' => $this->task->id, 'error' => $exception->getMessage()]);
        }
    }

    private function buildPrTitle(GitHubAppService $gitHub, Repository $repository, int $installationId): string
    {
        $prefix = $this->titlePrefix($gitHub, $repository, $installationId);
        $generated = (new PullRequestTitle)->generate($this->task);

        if ($generated !== null) {
            return $prefix . $generated;
        }

        if (Repository::isPublicByName($repository->slug)) {
            return $prefix . 'Changes by Yak';
        }

        $description = $this->task->description;

        // Character-aware truncation. `substr` slicing bytes mid-sequence
        // produces orphan continuation bytes that Guzzle refuses to encode.
        if (mb_strlen($description) > 60) {
            $description = mb_substr($description, 0, 57) . '...';
        }

        return $prefix . $description;
    }

    /**
     * Only setup work and changes confined to `.yak/` carry a prefix; the
     * changed files come from GitHub, and without them there is no prefix.
     */
    private function titlePrefix(GitHubAppService $gitHub, Repository $repository, int $installationId): string
    {
        if ($this->task->mode === TaskMode::Setup) {
            return 'Yak Setup: ';
        }

        try {
            $files = $gitHub->compareFilesOrFail($installationId, $repository->github_full_name, $repository->default_branch, (string) $this->task->branch_name);
        } catch (\Throwable) {
            return '';
        }

        $isOnlyYakFiles = $files !== null && $files !== []
            && collect($files)->every(fn (array $file): bool => str_starts_with($file['filename'], '.yak/'));

        return $isOnlyYakFiles ? 'Yak Setup: ' : '';
    }

    /**
     * After a follow-up lands, swap the description and screenshots blocks
     * so the body describes the PR as it now stands. The comment above is
     * the changelog; the body is the current state. Runs on green CI only,
     * so a follow-up that failed CI never rewrites the description. The
     * body's shape is read from the live body inside the body lock.
     */
    private function refreshOwnedSections(string $repoFullName, int $prNumber, bool $includeDescription = true): void
    {
        $update = $includeDescription && trim((string) $this->task->pr_body_update) !== '' ? (string) $this->task->pr_body_update : null;
        $builder = app(PullRequestBodyBuilder::class);

        if ($update === null && ! $builder->hasMedia($this->task)) {
            return;
        }

        $sections = [];
        $insertions = [];
        $liveBody = '';
        $updater = app(PullRequestBodyUpdater::class);

        try {
            $applied = $updater->setSectionsUsing($repoFullName, $prNumber, function (string $body) use ($update, $builder, &$sections, &$insertions, &$liveBody): array {
                $liveBody = $body;
                [$sections, $insertions] = $this->ownedSections($body, $update, $this->mediaSections($builder, $body));

                return $sections;
            });
            $skipped = array_values(array_diff(array_keys($sections), $applied));

            // A follow-up that captured screenshots for a PR opened without
            // any has no screenshots markers to swap, so the write skips
            // it. Insert the block right before the risk section, or before
            // the description of a PR opened before the risk section existed.
            if (isset($sections[PullRequestBodySections::SCREENSHOTS]) && in_array(PullRequestBodySections::SCREENSHOTS, $skipped, true)) {
                $insertions[PullRequestBodySections::SCREENSHOTS] = [
                    PullRequestBodySections::has($liveBody, PullRequestBodySections::RISK) ? PullRequestBodySections::RISK : PullRequestBodySections::DESCRIPTION,
                    $sections[PullRequestBodySections::SCREENSHOTS],
                ];
                $skipped = array_values(array_diff($skipped, [PullRequestBodySections::SCREENSHOTS]));
            }

            foreach ($insertions as $name => [$beforeName, $block]) {
                if ($updater->insertSectionBefore($repoFullName, $prNumber, $beforeName, $name, mb_convert_encoding($block, 'UTF-8', 'UTF-8'))) {
                    $applied[] = $name;
                } else {
                    $skipped[] = $name;
                }
            }

            TaskLogger::info($this->task, 'PR body sections refreshed', ['applied' => $applied, 'skipped' => $skipped]);
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('CreatePullRequestJob: failed to refresh PR body sections', [
                'task_id' => $this->task->id,
                'sections' => [...array_keys($sections), ...array_keys($insertions)],
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The media blocks a follow-up writes into this body. A body with the media layout gets both blocks, the
     * poster being the first tile of the screenshots block; a body of an older shape gets the screenshots
     * block it always had, and never rows. A screenshots block without media is left out, so a refresh never
     * empties one.
     *
     * @return array<string, string>
     */
    private function mediaSections(PullRequestBodyBuilder $builder, string $body): array
    {
        $empty = DescriptionSections::screenshots([]);
        $blocks = PullRequestBodySections::hasMediaLayout($body)
            ? $builder->mediaBlocks($this->task, onlyReady: true)
            : [PullRequestBodySections::SCREENSHOTS => $builder->legacyScreenshots($this->task)];

        return array_filter($blocks, fn (string $block, string $name): bool => $block !== '' && ! ($name === PullRequestBodySections::SCREENSHOTS && $block === $empty), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The sections a follow-up writes into this body, and the blocks to insert where the body has no markers
     * for them. The builder always writes the header block, so a body without it has the old shape and gets
     * the whole rewrite as its description.
     *
     * @param  array<string, string>  $media
     * @return array{0: array<string, string>, 1: array<string, array{0: string, 1: string}>}
     */
    private function ownedSections(string $body, ?string $update, array $media): array
    {
        $sections = [];
        $insertions = [];

        if ($update !== null && ! PullRequestBodySections::has($body, PullRequestBodySections::HEADER)) {
            $sections[PullRequestBodySections::DESCRIPTION] = PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, $update);
        } elseif ($update !== null) {
            $parts = AgentSummaryParts::fromMarkdown($update);
            $sections[PullRequestBodySections::DESCRIPTION] = DescriptionSections::summary($parts);
            $notes = DescriptionSections::notes($parts);

            if (PullRequestBodySections::has($body, PullRequestBodySections::NOTES)) {
                $sections[PullRequestBodySections::NOTES] = $notes ?: PullRequestBodySections::wrap(PullRequestBodySections::NOTES, '');
            } elseif ($notes !== '') {
                // The builder leaves the notes block out when the agent wrote none.
                $insertions[PullRequestBodySections::NOTES] = [PullRequestBodySections::CHANGES, $notes];
            }

            $sections[PullRequestBodySections::CHANGES] = DescriptionSections::changes($parts) ?: PullRequestBodySections::wrap(PullRequestBodySections::CHANGES, '');
        }

        $sections = [...$sections, ...$media];

        return [array_map(fn (string $section): string => mb_convert_encoding($section, 'UTF-8', 'UTF-8'), $sections), $insertions];
    }
}
