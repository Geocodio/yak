<?php

namespace App\Mcp\Tools;

use App\Mcp\ThreadTarget;
use App\Mcp\ThreadText;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\ThreadRepository;
use App\Services\BranchPreviewLookup;
use App\Services\Threads\Preview\ThreadPreviewStatus;
use App\Services\Threads\ThreadWalkthroughs;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('thread_pull_request')]
#[Description('The pull request of one thread, per repository: its link and state, the last CI result with failing checks, the latest Yak check verdict with open findings, the preview and the walkthrough. Read only, from what Yak stored last; it never calls GitHub. Use the id that find_threads or list_threads returned.')]
class ThreadPullRequest extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['thread' => $schema->string()->required()];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $reference = $request->get('thread');

        try {
            $target = ThreadTarget::read($caller, is_string($reference) ? $reference : '');
        } catch (ToolRefused $refusal) {
            return Response::text(ThreadText::answer($refusal->getMessage()));
        }

        $lines = [];

        foreach (ThreadRepository::query()->where('thread_id', $target->id)->orderBy('id')->get() as $row) {
            if ($row->pull_request_url === null) {
                $lines[] = "{$row->repo}: no pull request yet";

                continue;
            }

            $lines[] = "{$row->repo}: {$row->pull_request_url} ({$row->pull_request_state}" . ($row->pull_request_is_draft ? ', draft' : '') . ')';
            $lines[] = '  CI: ' . ($row->ci_status ?? 'no result yet');
            $failing = collect($row->ci_checks ?? [])->where('state', 'failing')->pluck('name')->map(fn ($name): string => ThreadText::oneLine((string) $name));

            if ($failing->isNotEmpty()) {
                $lines[] = '  Failing checks: ' . $failing->implode(', ');
            }

            array_push($lines, ...$this->reviewLines($row->pull_request_url));
        }

        $preview = app(ThreadPreviewStatus::class)->for($target);
        $deployment = app(BranchPreviewLookup::class)->forBranch($target->repo, $target->branch);
        $lines[] = 'Preview: ' . $preview['state'] . ($preview['url'] !== null ? ' ' . $preview['url'] : ($deployment !== null ? ' (branch deployment ' . $deployment->status->value . ')' : ''));

        $walkthrough = app(ThreadWalkthroughs::class)->current($target);
        $lines[] = $walkthrough === null ? 'Walkthrough: none' : 'Walkthrough ' . $walkthrough->number . ': ' . route('threads.show', $target);

        return Response::text(ThreadText::answer(implode("\n", $lines), $target, $caller->thread));
    }

    /**
     * @return list<string>
     */
    private function reviewLines(string $pullRequestUrl): array
    {
        $review = PrReview::query()->where('pr_url', $pullRequestUrl)->whereNull('dismissed_at')->latest('id')->first();

        if ($review === null) {
            return ['  Yak check: none yet'];
        }

        $lines = ['  Yak check: ' . ThreadText::oneLine((string) ($review->verdict ?? 'no verdict'))];
        $open = PrReviewComment::query()->whereHas('review', fn ($reviews) => $reviews->where('pr_url', $pullRequestUrl))
            ->whereHas('review', fn ($reviews) => $reviews->whereNull('dismissed_at'))
            ->where(fn ($status) => $status->whereNull('resolution_status')->orWhereNotIn('resolution_status', PrReviewFinding::CLOSED_STATUSES))->orderBy('id')->limit(20)->get();

        foreach ($open as $comment) {
            $lines[] = "  Open finding ({$comment->severity}): {$comment->file_path}:{$comment->line_number} " . ThreadText::oneLine($comment->body);
        }

        return $lines;
    }
}
