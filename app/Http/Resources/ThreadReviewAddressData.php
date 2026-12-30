<?php

namespace App\Http\Resources;

use App\Models\Artifact;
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
use Illuminate\Support\Collection;

/**
 * What a thread page shows of addressing review feedback: which pull requests the viewer
 * can address and how many items each has, the live plan card of the latest address turn, the review question card,
 * and the rounds that finished. Built from the database alone. The array shapes
 * are the source of truth for `ReviewAddress` in `resources/js/types/reviews.ts`.
 *
 * A plan item's `group` is `fixing`, `handled`, `asking` or `teammates`; its `status` is `queued`, `fixing`, `fixed`,
 * `held`, `handled`, `wont_fix`, `skipped`, `asking` or `withdrawn`. A reply's `status` is `ready`, `posting`, `posted`
 * or `failed`. A round's `state` is `requested`, `skipped` or `done`.
 *
 * @phpstan-import-type ReviewQuestionStep from ReviewQuestionCard
 * @phpstan-import-type ReviewQuestionFile from ReviewQuestionCard
 * @phpstan-import-type QuestionAttachment from ThreadQuestionData
 *
 * @phpstan-type AddressFinding array{id: int, severity: string, source: string, isQuestion: bool, file: string, line: int, proof: ?string, bodyHtml: string, pullRequest: array{number: int, repo: string}}
 * @phpstan-type AddressStep array{id: string, label: string, question: string, found: ?string, why: ?string, recommendation: ?string, isNew: bool, removedReason: ?string, multiSelect: bool, options: list<array{label: string, example: string, description: string, recommended: bool, attachments: list<QuestionAttachment>, previewHtml: ?string}>, context: list<QuestionAttachment>, isSent: bool, answer: ?array{choices: list<string>, other: ?string, byName: string, at: string}, draft: ?array{choices: list<string>, other: ?string}, finding: ?AddressFinding}
 * @phpstan-type AddressQuestions array{id: int, version: int, steps: list<AddressStep>, canAnswer: bool}
 * @phpstan-type AddressItem array{id: int, key: string, pullRequest: array{number: int, repo: string}, group: string, source: string, authorLogin: ?string, severity: ?string, isQuestion: bool, file: ?string, line: ?int, findingId: ?int, summary: string, status: string, why: ?string, sha: ?string, canTakeOff: bool, reply: ?array{body: string, status: string, error: ?string, canPost: bool}}
 * @phpstan-type AddressPlan array{runId: int, at: string, isRunning: bool, tier: ?string, closedNote: ?string, pullRequests: list<array{number: int, repo: string}>, items: list<AddressItem>}
 * @phpstan-type AddressRound array{id: int, at: string, pullRequest: array{number: int, repo: string, url: string}, tier: ?string, state: string, sha: ?string, testsPassed: ?bool, fixed: int, alreadyFixed: int, skipped: int, open: int, isQuick: bool}
 * @phpstan-type ReviewAddress array{
 *     pullRequests: list<array{url: string, number: int, repo: string, openItems: int, canAddress: bool}>,
 *     isAddressing: bool,
 *     plan: ?AddressPlan,
 *     questions: ?AddressQuestions,
 *     rounds: list<AddressRound>,
 * }
 */
final class ThreadReviewAddressData
{
    private const GROUPS = ['handled' => 'handled', 'wont_fix' => 'handled', 'skipped' => 'handled', 'withdrawn' => 'handled', 'asking' => 'asking'];

    /**
     * @param  list<array{pullRequest: array{number: int, repo: string, url: string, headSha: ?string}, isPrimary: bool, tier: ?array{level: string, reasons: list<array{code: string, text: string}>}, round: int, findings: array{open: int, addressed: int, total: int, notPosted: int}}>  $rows  the review rows of the thread
     * @return ReviewAddress
     */
    public static function for(Thread $thread, ?User $viewer, array $rows): array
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

        return [
            'pullRequests' => $pullRequests,
            'isAddressing' => $isAddressing,
            'plan' => $plan === null ? null : [...$plan, 'tier' => $tiers[(string) ReviewAddressItem::query()->where('task_run_id', $plan['runId'])->value('pr_url')] ?? null],
            'questions' => self::questions($thread, $canDrive, $viewer),
            'rounds' => self::rounds($thread),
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
    private static function questions(Thread $thread, bool $canDrive, ?User $viewer): ?array
    {
        $card = app(ReviewQuestionCards::class)->open($thread);

        if ($card === null) {
            return null;
        }

        $drafts = $viewer === null ? [] : ($card->drafts[(string) $viewer->id] ?? []);

        $findings = PrReviewFinding::query()->whereIn('id', array_filter(array_column($card->steps, 'findingId')))->get()->keyBy('id');
        $cards = app(ReviewQuestionCards::class);
        $ids = [];

        foreach ($card->steps as $step) {
            foreach ([$step['attachments'] ?? [], ...array_map(fn (array $option): array => $option['attachments'] ?? [], $step['options'])] as $files) {
                array_push($ids, ...array_column($files, 'artifactId'));
            }
        }

        $files = $ids === [] ? collect() : Artifact::query()->shared()->whereIn('public_id', $ids)->get()->keyBy('public_id');
        $isPublic = $thread->hasPublicRepoLimits();

        return [
            'id' => $card->id,
            'version' => $card->version,
            'canAnswer' => $canDrive,
            'steps' => array_map(function (array $step) use ($findings, $cards, $drafts, $files, $isPublic): array {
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
                    'options' => array_map(fn (array $option): array => [
                        'label' => $option['label'],
                        'example' => $option['example'] ?? '',
                        'description' => $option['description'],
                        'recommended' => $option['recommended'],
                        'attachments' => self::attachments($option['attachments'] ?? [], $files, $isPublic),
                        'previewHtml' => ($option['preview'] ?? null) === null ? null : Markdown::toHtml($option['preview']),
                    ], $step['options']),
                    'context' => self::attachments($step['attachments'] ?? [], $files, $isPublic),
                    'isSent' => ($step['sentAt'] ?? null) !== null,
                    'answer' => $step['answer'] === null ? null : ['choices' => $step['answer']['choices'], 'other' => $step['answer']['other'], 'byName' => $step['answer']['byName'], 'at' => $step['answer']['at']],
                    'draft' => isset($drafts[$step['id']]) ? ['choices' => $drafts[$step['id']]['choices'], 'other' => $drafts[$step['id']]['other']] : null,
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
     * @param  list<ReviewQuestionFile>  $stored
     * @param  Collection<string, Artifact>  $files  by public id
     * @return list<QuestionAttachment>
     */
    private static function attachments(array $stored, Collection $files, bool $isPublic): array
    {
        return array_map(fn (array $file): array => self::attachment($files->get($file['artifactId']), $file, $isPublic), $stored);
    }

    /**
     * One stored file as the thread's questions show it. A deleted file is a quiet tile; an HTML report in a thread
     * with public repo limits is never a live frame.
     *
     * @param  ReviewQuestionFile  $stored
     * @return QuestionAttachment
     */
    private static function attachment(?Artifact $file, array $stored, bool $isPublic): array
    {
        if ($file === null) {
            return ['id' => $stored['artifactId'], 'name' => $stored['caption'], 'alt' => $stored['caption'], 'kind' => 'file', 'url' => '', 'rawUrl' => '', 'missing' => true];
        }

        $attachment = ThreadQuestionData::attachment($file, $stored['caption']);

        return $isPublic && $attachment['kind'] === 'report' ? [...$attachment, 'kind' => 'file'] : $attachment;
    }

    /**
     * @return list<AddressRound>
     */
    private static function rounds(Thread $thread): array
    {
        $rounds = ReviewAddressRound::query()->where('thread_id', $thread->id)->orderBy('id')->get();
        $handled = ReviewAddressItem::query()->whereIn('task_run_id', $rounds->pluck('task_run_id')->filter()->all())->where('status', 'handled')->get(['task_run_id', 'pr_url'])->countBy(fn (ReviewAddressItem $item): string => "{$item->task_run_id}|{$item->pr_url}");

        $runIds = $rounds->pluck('task_run_id')->filter()->unique()->all();
        $quickRunIds = ThreadTurnMessage::query()->whereIn('task_run_id', TaskRun::query()->whereKey($runIds)->pluck('id'))->where('intent', ReviewAddressFlow::INTENT_APPLY)->pluck('task_run_id')->flip();

        return array_values($rounds->map(fn (ReviewAddressRound $round): array => [
            'id' => $round->id,
            'at' => (string) $round->created_at?->toIso8601String(),
            'pullRequest' => ['number' => $round->pr_number, 'repo' => $round->repo, 'url' => $round->pr_url],
            'tier' => $round->tier,
            'state' => $round->state,
            'sha' => $round->sha === null ? null : substr($round->sha, 0, 7),
            'testsPassed' => $round->tests_passed,
            // A turn that pushed nothing only found out that its fixes were there already.
            'fixed' => $round->pushed_shas === [] ? 0 : $round->fixed_count,
            'alreadyFixed' => $handled->get("{$round->task_run_id}|{$round->pr_url}", 0) + ($round->pushed_shas === [] ? $round->fixed_count : 0),
            'skipped' => $round->skipped_count,
            'open' => $round->open_count,
            'isQuick' => $quickRunIds->has($round->task_run_id ?? 0),
        ])->all());
    }
}
