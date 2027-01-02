<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\AgentSummaryParts;
use App\DataTransferObjects\PullRequestChangeReport;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Enums\ConcernCheckFailure;
use App\Enums\CoOwnerRequestStatus;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\ChainMediaResolver;
use App\Services\PullRequestBodySections;
use App\Services\PullRequestBodyUpdater;
use App\Services\PullRequestDescription\DescriptionImages;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Services\PullRequestDescription\OwnedPullRequest;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use App\Services\PullRequestDescription\RiskReporter;
use App\Services\ReviewApprovalPolicy;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Recomputes the parts of a pull request description that depend on its
 * diff: the risk and changes sections and the risk label, and places the
 * header image, the media rows with the walkthrough poster, and the maps row. The text goes in first, with the
 * images that already exist for this head, so the description is right even
 * when an image cannot be drawn; missing images are drawn after it and
 * written in a second write. The job syncs the head the pull request has
 * when it runs, and one job waits per pull request, so a burst of pushes
 * produces one sync. A pull request whose author is not Yak's app gets no
 * write at all.
 */
class SyncPullRequestDescriptionJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    /** A GitHub error or a busy body lock is retried twice; waiting behind another sync releases the job without an exception. */
    public int $maxExceptions = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(
        public readonly string $repoSlug,
        public readonly int $prNumber,
    ) {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "{$this->repoSlug}#{$this->prNumber}";
    }

    /**
     * Two syncs of one pull request never run at once: the second waits for the first and then syncs the head it finds.
     *
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->uniqueId()))->releaseAfter(15)->expireAfter(300)];
    }

    /** A job released while it waits for another sync is not a failure. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    public function handle(GitHubAppService $github, RiskReporter $riskReporter, DescriptionImages $images, PullRequestBodyUpdater $updater): void
    {
        $owned = OwnedPullRequest::find($this->repoSlug, $this->prNumber);
        $repository = Repository::where('slug', $this->repoSlug)->first();

        if ($owned === null || $repository === null) {
            return;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $fullName = $repository->github_full_name;
        $pullRequest = $github->getPullRequest($installationId, $fullName, $this->prNumber);

        $botLogin = $github->confirmedAppBotLogin();

        if ($botLogin === null) {
            throw new \RuntimeException('Yak could not confirm its own bot login, so the pull request\'s author cannot be checked.');
        }

        if (! OwnedPullRequest::isYours($pullRequest, $botLogin, $fullName, $this->prNumber)) {
            Log::channel('yak')->warning('SyncPullRequestDescriptionJob: the description was not synced because the pull request\'s author is not Yak\'s bot', [
                'repo' => $this->repoSlug,
                'pr_number' => $this->prNumber,
                'author_login' => (string) ($pullRequest['user']['login'] ?? ''),
                'bot_login' => $botLogin,
            ]);

            return;
        }

        $headSha = (string) ($pullRequest['head']['sha'] ?? '');

        if (($pullRequest['state'] ?? null) !== 'open' || $headSha === '') {
            return;
        }

        $files = array_values($github->listPullRequestFilesOrFail($installationId, $fullName, $this->prNumber));
        $riskReport = $riskReporter->report($repository, array_values(app(ReviewApprovalPolicy::class)->withMissingPatches($repository, $pullRequest, $files)));

        // A classifier error is usually transient: the sync is retried, and only the last allowed exception writes the failed state.
        if ($riskReport->failure === ConcernCheckFailure::ClassifierError && $this->exceptionCount() + 1 < $this->maxExceptions) {
            throw new \RuntimeException('The concern classifier failed, so the description sync is retried.');
        }

        $isPublic = Repository::isPublicByName($this->repoSlug);
        $context = [
            'changeReport' => PullRequestChangeReport::fromFiles($files),
            'riskReport' => $riskReport,
            'coOwnerName' => $isPublic ? null : $this->coOwnerName($owned),
            'concernsUrl' => $isPublic ? null : route('repos.approvals.show', $repository),
        ];
        $body = (string) ($pullRequest['body'] ?? '');
        $cutOwner = $owned->task !== null && PullRequestBodySections::has($body, PullRequestBodySections::HEADER) && PullRequestBodySections::has($body, PullRequestBodySections::WALKTHROUGH)
            ? app(ChainMediaResolver::class)->newestWithRole($owned->task, 'cut')
            : null;
        $existing = $this->images($images, $owned, $cutOwner, $body, $headSha, $context, render: false);

        $updater->setSectionsUsing($fullName, $this->prNumber, fn (string $liveBody): array => $this->sections($owned, $existing, $context, $liveBody));
        $github->replaceRiskLabel(
            $installationId,
            $fullName,
            $this->prNumber,
            $context['riskReport']->level,
        );

        try {
            $rendered = $this->images($images, $owned, $cutOwner, $body, $headSha, $context, render: true);

            if ($rendered === $existing) {
                return;
            }

            // A push during the render started a newer sync, which writes its own images.
            $isHeadCurrent = ($github->getPullRequest($installationId, $fullName, $this->prNumber)['head']['sha'] ?? null) === $headSha;

            if ($isHeadCurrent) {
                $updater->setSectionsUsing($fullName, $this->prNumber, fn (string $liveBody): array => $this->sections($owned, $rendered, $context, $liveBody));
            }
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('SyncPullRequestDescriptionJob: adding the images failed', [
                'repo' => $this->repoSlug,
                'pr_number' => $this->prNumber,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * How many runs of this job ended in an exception, as the queue worker counts them for `maxExceptions`.
     * `attempts()` does not work here: it also counts each wait for the lock.
     */
    private function exceptionCount(): int
    {
        return (int) Cache::get('job-exceptions:' . $this->job?->uuid(), 0);
    }

    /**
     * The images of the sections the body has markers for. With `$render` false they are only looked up.
     *
     * @param  array{changeReport: PullRequestChangeReport, riskReport: PullRequestRiskReport, coOwnerName: ?string, concernsUrl: ?string}  $context
     * @return array{header: array{light: string, dark: ?string, narrow: array{light: string, dark: ?string}|null, isCard: bool}|null, changes: array{light: string, dark: ?string}|null, poster: array{light: string, dark: ?string}|null}
     */
    private function images(DescriptionImages $images, OwnedPullRequest $owned, ?YakTask $cutOwner, string $body, string $headSha, array $context, bool $render): array
    {
        $none = ['header' => null, 'changes' => null, 'poster' => null];

        if ($owned->imageOwner === null) {
            return $none;
        }

        $has = fn (string $name): bool => PullRequestBodySections::has($body, $name);

        return [
            'header' => $has(PullRequestBodySections::HEADER) && ! Repository::isPublicByName($this->repoSlug) ? $images->header($owned->task ?? $owned->imageOwner, $render) : null,
            'changes' => $has(PullRequestBodySections::RISK) ? $images->changes($owned->imageOwner, $headSha, $context['changeReport'], $render) : null,
            'poster' => match (true) {
                $cutOwner === null => null,
                $render => $images->poster($cutOwner),
                default => $images->existingPoster($cutOwner),
            },
        ];
    }

    /**
     * The wrapped sections to write; the header is left out without an image. A body with the media layout gets
     * both media blocks in the same update, the poster being the first tile of the screenshots block, and the
     * risk block holds the files changed map.
     *
     * @param  array{header: array{light: string, dark: ?string, narrow: array{light: string, dark: ?string}|null, isCard: bool}|null, changes: array{light: string, dark: ?string}|null, poster: array{light: string, dark: ?string}|null}  $images
     * @param  array{changeReport: PullRequestChangeReport, riskReport: PullRequestRiskReport, coOwnerName: ?string, concernsUrl: ?string}  $context
     * @return array<string, string>
     */
    private function sections(OwnedPullRequest $owned, array $images, array $context, string $liveBody): array
    {
        $detailBlock = DescriptionSections::changesDetail($liveBody);
        $headerTask = $owned->task ?? $owned->imageOwner;
        $sections = [];

        // A public repository always gets its own header and closing line, so an older private header goes.
        if (Repository::isPublicByName($this->repoSlug)) {
            $sections[PullRequestBodySections::HEADER] = $headerTask === null
                ? PullRequestBodySections::wrap(PullRequestBodySections::HEADER, '')
                : DescriptionSections::header($headerTask, row: $owned->threadRepository);
            $sections[PullRequestBodySections::CLOSING] = DescriptionSections::closing($this->repoSlug, $headerTask);
        } elseif ($headerTask !== null && $images['header'] !== null) {
            $sections[PullRequestBodySections::HEADER] = DescriptionSections::header($headerTask, $images['header'], $owned->threadRepository);
        }

        if ($owned->task !== null && PullRequestBodySections::hasMediaLayout($liveBody)) {
            $sections = [...$sections, ...app(PullRequestBodyBuilder::class)->mediaBlocks($owned->task, $images['poster']['light'] ?? null, onlyReady: true)];
        }

        $sections[PullRequestBodySections::RISK] = DescriptionSections::risk($context['riskReport'], $context['concernsUrl'], $context['coOwnerName'], $images['changes'], $context['changeReport']);
        $sections[PullRequestBodySections::CHANGES] = DescriptionSections::changes(new AgentSummaryParts('', null, null, null), $detailBlock)
            ?: PullRequestBodySections::wrap(PullRequestBodySections::CHANGES, '');

        return array_map(fn (string $section): string => mb_convert_encoding($section, 'UTF-8', 'UTF-8'), $sections);
    }

    private function coOwnerName(OwnedPullRequest $owned): ?string
    {
        if ($owned->task === null) {
            return null;
        }

        return CoOwnerRequest::where('root_task_id', $owned->task->rootTask()->id)
            ->where('status', CoOwnerRequestStatus::Approved)
            ->latest('id')
            ->first()?->decidedBy?->name;
    }
}
