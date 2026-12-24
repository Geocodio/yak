<?php

namespace App\Services\PullRequestDescription;

use App\DataTransferObjects\AgentSummaryParts;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\ChainMediaResolver;
use App\Services\CiFailure\CiFailureOutcome;
use App\Services\PullRequestBodySections;
use App\Services\Threads\PullRequests\SiblingBlock;
use App\Services\WalkthroughPrSection;

/**
 * Assembles the body of a new pull request from the marked sections, in
 * reading order. A section with nothing to say is left out, except the
 * header, walkthrough, screenshots, risk and changes blocks, which later writes fill in.
 * Building a body never renders an image.
 */
class PullRequestBodyBuilder
{
    public function __construct(private readonly DescriptionImages $images) {}

    /**
     * @param  AgentSummaryParts|null  $parts  The agent's text when it is not the report of the task's work.
     */
    public function build(YakTask $task, ?string $coOwnerName = null, ?AgentSummaryParts $parts = null): string
    {
        $parts ??= AgentSummaryParts::fromMarkdown($task->source === 'ci-failure'
            ? CiFailureOutcome::withoutLine(WorkReport::forTask($task))
            : WorkReport::forTask($task));

        $isPublic = Repository::isPublicByName((string) $task->repo);

        if ($isPublic) {
            $coOwnerName = null;
        }

        $header = DescriptionSections::header($task);
        $summary = DescriptionSections::summary($parts);

        $blocks = [
            // A public pull request opens with what changed; its header block only says which issue it closes.
            ...($isPublic ? [$summary, $header] : [$header, $summary]),
            ...array_values($this->mediaBlocks($task)),
            $coOwnerName !== null ? DescriptionSections::coOwnerApproval($coOwnerName) : PullRequestBodySections::wrap(PullRequestBodySections::RISK, ''),
            DescriptionSections::notes($parts),
            DescriptionSections::changes($parts) ?: PullRequestBodySections::wrap(PullRequestBodySections::CHANGES, ''),
            $task->thread_id !== null ? PullRequestBodySections::wrap(PullRequestBodySections::SIBLINGS, '') : '',
            DescriptionSections::closing((string) $task->repo, $task),
        ];

        return implode("\n\n", array_filter($blocks, fn (string $block): bool => $block !== ''));
    }

    /**
     * The body of a pull request of a thread's extra repository, which has no task of its own. Its header
     * describes the root task of the thread's newest task and names the preview of this row's branch.
     */
    public function buildForThreadRepository(AgentSummaryParts $parts, Thread $thread, ThreadRepository $row): string
    {
        $siblings = app(SiblingBlock::class)->render($thread, $row) ?? '';
        $newestTask = YakTask::query()->withoutGlobalScopes()->where('thread_id', $thread->id)->latest('id')->first();

        $blocks = [
            $newestTask === null ? PullRequestBodySections::wrap(PullRequestBodySections::HEADER, '') : DescriptionSections::header($newestTask, row: $row),
            DescriptionSections::summary($parts),
            PullRequestBodySections::wrap(PullRequestBodySections::RISK, ''),
            DescriptionSections::notes($parts),
            DescriptionSections::changes($parts),
            PullRequestBodySections::wrap(PullRequestBodySections::SIBLINGS, $siblings),
            DescriptionSections::closing($row->repo, $newestTask),
        ];

        return implode("\n\n", array_filter($blocks, fn (string $block): bool => $block !== ''));
    }

    /**
     * The walkthrough and the screenshots blocks of a task, keyed by section name. The screenshots block holds
     * the media rows: the walkthrough poster first, then every screenshot of the chain, so one place lays
     * out both and the poster can share a row with a screenshot. The walkthrough block then holds text only:
     * the "rendering" line, the plain link when the walkthrough has no image, or nothing.
     *
     * The walkthrough is the one of the newest task of the chain that has a cut, shown with `$posterUrl`, else
     * its stored poster, else its thumbnail. The PR opens on green CI, usually before the render finishes, so a
     * task waiting on its render gets a placeholder the render replaces. With `$onlyReady` the walkthrough
     * block is left out unless a cut exists, so a refresh never replaces a text state it does not know.
     *
     * @return array<string, string>
     */
    public function mediaBlocks(YakTask $task, ?string $posterUrl = null, bool $onlyReady = false): array
    {
        $resolver = app(ChainMediaResolver::class);
        $cutOwner = $resolver->newestWithRole($task, 'cut');
        $screenshotOwner = $resolver->newestWithRole($task, 'screenshot');
        $isPublic = Repository::isPublicByName((string) $task->repo);
        $blocks = [];

        if ($cutOwner !== null) {
            $posterUrl ??= $this->images->existingPoster($cutOwner)['light'] ?? null;
            $blocks[PullRequestBodySections::WALKTHROUGH] = WalkthroughPrSection::readyFor($cutOwner, $posterUrl, $isPublic);
        } elseif (! $onlyReady) {
            $blocks[PullRequestBodySections::WALKTHROUGH] = $this->hasRenderableCapture($task) || $task->thread?->walkthrough_requested_at !== null ? WalkthroughPrSection::pending() : WalkthroughPrSection::unavailable();
        }

        $blocks[PullRequestBodySections::SCREENSHOTS] = DescriptionSections::screenshots(
            $screenshotOwner === null ? [] : $this->screenshotEntries($screenshotOwner),
            $cutOwner === null ? null : WalkthroughPrSection::posterTile($cutOwner, $posterUrl, ! $isPublic),
        );

        return $blocks;
    }

    /** The screenshots block of a body written before the media rows; an empty string without screenshots. */
    public function legacyScreenshots(YakTask $task): string
    {
        $owner = app(ChainMediaResolver::class)->newestWithRole($task, 'screenshot');

        return $owner === null ? '' : DescriptionSections::legacyScreenshots($this->screenshotEntries($owner));
    }

    /** Whether the chain has a screenshot or a walkthrough cut. */
    public function hasMedia(YakTask $task): bool
    {
        $resolver = app(ChainMediaResolver::class);

        return $resolver->newestWithRole($task, 'screenshot') !== null || $resolver->newestWithRole($task, 'cut') !== null;
    }

    /**
     * @return array<int, array{caption: ?string, url: string}>
     */
    private function screenshotEntries(YakTask $owner): array
    {
        return $owner->artifacts()->role('screenshot')->orderBy('id')->get()->map(fn (Artifact $artifact): array => [
            'caption' => $artifact->caption,
            'url' => $this->permanentUrl($artifact),
        ])->all();
    }

    /**
     * A screenshot's link lasts while its pull request is open: the token is issued here and revoked when
     * the pull request is merged or closed.
     */
    private function permanentUrl(Artifact $artifact): string
    {
        $artifact->issuePublicToken();

        return (string) $artifact->publicUrl();
    }

    /**
     * The v3 pipeline needs both a script and a manifest artifact; the legacy
     * v2 pipeline renders from raw footage alone.
     */
    public function hasRenderableCapture(YakTask $task): bool
    {
        if ($task->artifacts()->rawFootage()->exists()) {
            return true;
        }

        return $task->artifacts()->role('script')->exists()
            && $task->artifacts()->role('manifest')->exists();
    }
}
