<?php

namespace App\Http\Resources;

use App\Models\PrReviewFinding;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadTurns;
use App\Support\Markdown;

/**
 * What a thread page shows of addressing review feedback: which pull requests the viewer
 * can address and how many items each has, the live plan card of the latest address turn, the review question card,
 * the rounds that finished, and which review cards offer quick Apply. Built from the database alone. The array shapes
 * are the source of truth for `ReviewAddress` in `resources/js/types/reviews.ts`.
 *
 * A plan item's `group` is `fixing`, `handled`, `asking` or `teammates`; its `status` is `queued`, `fixing`, `fixed`,
 * `held`, `handled`, `wont_fix`, `skipped`, `asking` or `withdrawn`. A reply's `status` is `ready`, `posting`, `posted`
 * or `failed`. A round's `state` is `requested`, `skipped` or `done`.
 *
 * @phpstan-import-type ReviewQuestionStep from ReviewQuestionCard
 *
 * @phpstan-type AddressFinding array{id: int, severity: string, source: string, isQuestion: bool, file: string, line: int, proof: ?string, bodyHtml: string, pullRequest: array{number: int, repo: string}}
 * @phpstan-type AddressStep array{id: string, label: string, question: string, found: ?string, why: ?string, recommendation: ?string, isNew: bool, removedReason: ?string, multiSelect: bool, options: list<array{label: string, example: string, description: string, recommended: bool}>, answer: ?array{choices: list<string>, other: ?string, byName: string, at: string}, finding: ?AddressFinding}
 * @phpstan-type AddressQuestions array{id: int, version: int, steps: list<AddressStep>, canAnswer: bool}
 * @phpstan-type AddressItem array{id: int, key: string, pullRequest: array{number: int, repo: string}, group: string, source: string, authorLogin: ?string, severity: ?string, isQuestion: bool, file: ?string, line: ?int, findingId: ?int, summary: string, status: string, why: ?string, sha: ?string, canTakeOff: bool, reply: ?array{body: string, status: string, error: ?string, canPost: bool}}
 * @phpstan-type AddressPlan array{runId: int, at: string, isRunning: bool, tier: ?string, closedNote: ?string, pullRequests: list<array{number: int, repo: string}>, items: list<AddressItem>}
 * @phpstan-type AddressRound array{id: int, at: string, pullRequest: array{number: int, repo: string, url: string}, tier: ?string, state: string, sha: ?string, testsPassed: ?bool, fixed: int, skipped: int, open: int, isQuick: bool}
 * @phpstan-type ReviewAddress array{
 *     pullRequests: list<array{url: string, number: int, repo: string, openItems: int, canAddress: bool}>,
 *     isAddressing: bool,
 *     plan: ?AddressPlan,
 *     questions: ?AddressQuestions,
 *     rounds: list<AddressRound>,
 *     quickApply: list<string>,
 * }
 */
final class ThreadReviewAddressData
{
    private const GROUPS = ['handled' => 'handled', 'wont_fix' => 'handled', 'skipped' => 'handled', 'withdrawn' => 'handled', 'asking' => 'asking'];

    /**
     * @param  list<array{pullRequest: array{number: int, repo: string, url: string, headSha: ?string}, isPrimary: bool, tier: ?array{level: string, reasons: list<array{code: string, text: string}>}, round: int, findings: array{open: int, addressed: int, total: int, notPosted: int}}>  $rows  the review rows of the thread
     * @param  list<array{key: string, kind: string, pullRequest: array{number: int, url: string, repo: string}}>  $events
     * @return ReviewAddress
     */
    public static function for(Thread $thread, ?User $viewer, array $rows, array $events): array
    {
        $canDrive = $viewer !== null && app(ThreadAccess::class)->canDrive($viewer, $thread);
        $counts = app(ReviewAddressItems::class)->counts($thread);
        $running = app(ReviewAddressFlow::class)->runningAddressTurn($thread);
        $isAddressing = $running !== null;
        $plan = self::plan($thread, $canDrive);
        $tiers = [];

        $pullRequests = [];

        foreach ($rows as $row) {
            $url = $row['pullRequest']['url'];
            $tiers[$url] = $row['tier']['level'] ?? null;
            $pullRequests[] = [
                'url' => $url,
                'number' => $row['pullRequest']['number'],
                'repo' => $row['pullRequest']['repo'],
                'openItems' => $counts[$url] ?? 0,
                'canAddress' => $canDrive && $row['isPrimary'],
            ];
        }

        // The quick card offers Apply on the latest posted round of a quick pull request the viewer can address.
        $quickApply = [];
        $latestEvents = collect($events)->where('kind', 'review_posted')->keyBy(fn (array $event): string => $event['pullRequest']['url']);

        foreach ($pullRequests as $pullRequest) {
            $event = $latestEvents->get($pullRequest['url']);

            if ($event !== null && $pullRequest['canAddress'] && ! $isAddressing && ($tiers[$pullRequest['url']] ?? null) === 'quick' && $pullRequest['openItems'] > 0) {
                $quickApply[] = $event['key'];
            }
        }

        return [
            'pullRequests' => $pullRequests,
            'isAddressing' => $isAddressing,
            'plan' => $plan === null ? null : [...$plan, 'tier' => $tiers[(string) ReviewAddressItem::query()->where('task_run_id', $plan['runId'])->value('pr_url')] ?? null],
            'questions' => self::questions($thread, $canDrive),
            'rounds' => self::rounds($thread),
            'quickApply' => $quickApply,
        ];
    }

    /**
     * @return array{runId: int, at: string, isRunning: bool, tier: null, closedNote: ?string, pullRequests: list<array{number: int, repo: string}>, items: list<AddressItem>}|null
     */
    private static function plan(Thread $thread, bool $canDrive): ?array
    {
        $items = app(ReviewAddressItems::class)->plan($thread);
        $first = $items->first();

        if ($first === null || $first->task_run_id === null) {
            return null;
        }

        $runId = $first->task_run_id;

        // The quick path has no plan card.
        if (ThreadTurnMessage::query()->where('task_run_id', $runId)->where('intent', ReviewAddressFlow::INTENT_APPLY)->exists()) {
            return null;
        }

        $run = TaskRun::query()->find($runId);
        $isRunning = $run !== null && ThreadTurns::activeTurn($thread)?->id === $runId;
        $closed = $items->first(fn (ReviewAddressItem $item): bool => str_starts_with((string) $item->why, 'The pull request was '));

        return [
            'runId' => $runId,
            'at' => ($run->started_at ?? $first->created_at)?->toIso8601String() ?? now()->toIso8601String(),
            'isRunning' => $isRunning,
            'tier' => null,
            'closedNote' => $closed === null ? null : "#{$closed->pr_number} was " . (str_contains((string) $closed->why, 'merged') ? 'merged' : 'closed') . ' before Yak finished.',
            'pullRequests' => array_values($items->unique('pr_url')->map(fn (ReviewAddressItem $item): array => ['number' => $item->pr_number, 'repo' => $item->repo])->all()),
            'items' => array_values($items->map(fn (ReviewAddressItem $item): array => [
                'id' => $item->id,
                'key' => $item->item_key,
                'pullRequest' => ['number' => $item->pr_number, 'repo' => $item->repo],
                'group' => $item->isFromTeammate() ? 'teammates' : (self::GROUPS[$item->status] ?? 'fixing'),
                'source' => $item->source,
                'authorLogin' => $item->author_login,
                'severity' => $item->severity,
                'isQuestion' => $item->is_question,
                'file' => $item->file_path,
                'line' => $item->line_number,
                'findingId' => $item->kind === ReviewAddressItem::KIND_FINDING ? $item->subjectId() : null,
                'summary' => $item->summary,
                'status' => $item->status,
                'why' => $item->why,
                'sha' => $item->sha === null ? null : substr($item->sha, 0, 7),
                'canTakeOff' => $canDrive && $isRunning && $item->status === 'queued',
                'reply' => $item->reply_body === null || ! $item->isFromTeammate() ? null : [
                    'body' => $item->reply_body,
                    'status' => (string) $item->reply_status,
                    'error' => $item->reply_error,
                    'canPost' => $canDrive && in_array($item->reply_status, ['ready', 'failed'], true),
                ],
            ])->all()),
        ];
    }

    /**
     * @return AddressQuestions|null
     */
    private static function questions(Thread $thread, bool $canDrive): ?array
    {
        $card = app(ReviewQuestionCards::class)->open($thread);

        if ($card === null) {
            return null;
        }

        $findings = PrReviewFinding::query()->whereIn('id', array_filter(array_column($card->steps, 'findingId')))->get()->keyBy('id');
        $cards = app(ReviewQuestionCards::class);

        return [
            'id' => $card->id,
            'version' => $card->version,
            'canAnswer' => $canDrive,
            'steps' => array_map(function (array $step) use ($findings, $cards): array {
                $finding = $step['findingId'] === null ? null : $findings->get($step['findingId']);

                return [
                    'id' => $step['id'],
                    'label' => $cards->label($step),
                    'question' => $step['question'],
                    'found' => $step['found'] ?? null,
                    'why' => $step['why'],
                    'recommendation' => $step['recommendation'] ?? null,
                    'isNew' => $step['addedInVersion'] > 1,
                    'removedReason' => $step['removedReason'],
                    'multiSelect' => $step['multiSelect'],
                    'options' => array_map(fn (array $option): array => ['label' => $option['label'], 'example' => $option['example'] ?? '', 'description' => $option['description'], 'recommended' => $option['recommended']], $step['options']),
                    'answer' => $step['answer'] === null ? null : ['choices' => $step['answer']['choices'], 'other' => $step['answer']['other'], 'byName' => $step['answer']['byName'], 'at' => $step['answer']['at']],
                    'finding' => $finding === null ? null : [
                        'id' => $finding->id,
                        'severity' => $finding->severity,
                        'source' => $finding->source,
                        'isQuestion' => $finding->is_question,
                        'file' => $finding->file_path,
                        'line' => $finding->line_number,
                        'proof' => in_array($finding->proof_status, ['reproduced', 'traced'], true) ? $finding->proof_status : null,
                        'bodyHtml' => Markdown::toHtml($finding->body),
                        'pullRequest' => ['number' => $finding->pr_number, 'repo' => $finding->repo],
                    ],
                ];
            }, $card->steps),
        ];
    }

    /**
     * @return list<AddressRound>
     */
    private static function rounds(Thread $thread): array
    {
        return array_values(ReviewAddressRound::query()->where('thread_id', $thread->id)->orderBy('id')->get()->map(fn (ReviewAddressRound $round): array => [
            'id' => $round->id,
            'at' => (string) $round->created_at?->toIso8601String(),
            'pullRequest' => ['number' => $round->pr_number, 'repo' => $round->repo, 'url' => $round->pr_url],
            'tier' => $round->tier,
            'state' => $round->state,
            'sha' => $round->sha === null ? null : substr($round->sha, 0, 7),
            'testsPassed' => $round->tests_passed,
            'fixed' => $round->fixed_count,
            'skipped' => $round->skipped_count,
            'open' => $round->open_count,
            'isQuick' => TaskRun::query()->whereKey($round->task_run_id)->exists()
                && ThreadTurnMessage::query()->where('task_run_id', $round->task_run_id)->where('intent', ReviewAddressFlow::INTENT_APPLY)->exists(),
        ])->all());
    }
}
