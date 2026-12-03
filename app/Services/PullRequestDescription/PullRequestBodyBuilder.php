<?php

namespace App\Services\PullRequestDescription;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\AgentSummaryParts;
use App\Models\Artifact;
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
 * header, walkthrough, risk and changes blocks, which later writes fill in.
 * Building a body never renders an image.
 */
class PullRequestBodyBuilder
{
    public function __construct(private readonly GitHubAppService $gitHub, private readonly DescriptionImages $images) {}

    /**
     * @param  AgentSummaryParts|null  $parts  The agent's text when it is not the task's own result summary.
     */
    public function build(YakTask $task, ?string $coOwnerName = null, ?AgentSummaryParts $parts = null): string
    {
        $summary = $task->source === 'ci-failure'
            ? CiFailureOutcome::withoutLine($task->result_summary)
            : $task->result_summary;
        $parts ??= AgentSummaryParts::fromMarkdown($summary);

        $blocks = [
            DescriptionSections::header($task),
            DescriptionSections::summary($parts),
            $this->walkthrough($task),
            $this->screenshots($task),
            $coOwnerName !== null ? DescriptionSections::coOwnerApproval($coOwnerName) : PullRequestBodySections::wrap(PullRequestBodySections::RISK, ''),
            DescriptionSections::notes($parts),
            DescriptionSections::changes(null, $parts) ?: PullRequestBodySections::wrap(PullRequestBodySections::CHANGES, ''),
            $task->thread_id !== null ? PullRequestBodySections::wrap(PullRequestBodySections::SIBLINGS, '') : '',
            DescriptionSections::closing($this->gitHub->appBotLogin()),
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
            DescriptionSections::changes(null, $parts),
            PullRequestBodySections::wrap(PullRequestBodySections::SIBLINGS, $siblings),
            DescriptionSections::closing($this->gitHub->appBotLogin()),
        ];

        return implode("\n\n", array_filter($blocks, fn (string $block): bool => $block !== ''));
    }

    /**
     * The owned screenshots block, from the newest task of the chain that captured any, or an empty string
     * when no task of the chain captured one.
     */
    public function screenshots(YakTask $task): string
    {
        $owner = app(ChainMediaResolver::class)->newestWithRole($task, 'screenshot');

        if ($owner === null) {
            return '';
        }

        return DescriptionSections::screenshots(
            $owner->artifacts()->role('screenshot')->orderBy('id')->get()->map(fn (Artifact $artifact): array => [
                'caption' => $artifact->caption,
                'url' => $this->permanentUrl($artifact),
            ])->all(),
        );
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
     * The walkthrough of the newest task of the chain that has a cut, with its poster when one is drawn. The
     * PR opens on green CI, usually before the render finishes, so a task waiting on its render gets a
     * placeholder the render replaces. Without either the block is empty, so a later render fills it in place.
     */
    private function walkthrough(YakTask $task): string
    {
        $owner = app(ChainMediaResolver::class)->newestWithRole($task, 'cut');

        if ($owner === null) {
            return $this->hasRenderableCapture($task) ? WalkthroughPrSection::pending() : WalkthroughPrSection::unavailable();
        }

        return WalkthroughPrSection::readyFor($owner, $this->images->existingPoster($owner)['light'] ?? null);
    }

    /**
     * The v3 pipeline needs both a script and a manifest artifact; the legacy
     * v2 pipeline renders from raw footage alone.
     */
    private function hasRenderableCapture(YakTask $task): bool
    {
        if ($task->artifacts()->rawFootage()->exists()) {
            return true;
        }

        return $task->artifacts()->role('script')->exists()
            && $task->artifacts()->role('manifest')->exists();
    }
}
