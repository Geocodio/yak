<?php

namespace App\Http\Resources;

use App\Enums\DecisionChoice;
use App\Enums\DecisionPick;
use App\Enums\DecisionState;
use App\Enums\NoteState;
use App\Enums\NoteSurface;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadNote;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadView;
use App\Models\User;
use App\Services\Threads\Decisions\DecisionText;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use App\Support\SecretRedactor;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What happened in a shared thread since a person last looked, built from stored records only: who asked, how each
 * request ended in Claude's own closing line, comments of others. Claude writes none of it. Each kind of item has one
 * private method, so a later kind adds its own method and one line in `for`.
 *
 * @phpstan-type PersonRef array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}
 * @phpstan-type RecapItem array{kind: string, at: string, person: ?PersonRef, text: string, sequence: int}
 * @phpstan-type RunSummary array{runId: string, afterSequence: int, isActive: bool, startedAt: ?string, requester: ?PersonRef, stoppedBy: ?PersonRef}
 */
class ThreadRecapData
{
    public const MAX_ITEMS = 8;

    public const CLOSING_LINE_LIMIT = 160;

    public const EXCERPT_LIMIT = 120;

    public const REQUEST_LIMIT = 80;

    /**
     * The last plain line of Claude's final result text, without code, markdown or secrets.
     */
    public static function closingLine(?string $resultText): ?string
    {
        if ($resultText === null || trim($resultText) === '') {
            return null;
        }

        $isInFence = false;
        $closing = null;

        foreach (explode("\n", SecretRedactor::redact($resultText)) as $raw) {
            $line = trim($raw);

            if (str_starts_with($line, '```') || str_starts_with($line, '~~~')) {
                $isInFence = ! $isInFence;

                continue;
            }

            if ($isInFence || str_starts_with($line, '[Yak:')) {
                continue;
            }

            $line = preg_replace('/^(?:(?:#+|>|[-*+]|\d+\.)\s*)+/', '', $line) ?? $line;
            $line = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $line) ?? $line;
            $line = str_replace(['**', '__', '`'], '', $line);
            $line = trim(preg_replace('/\s+/', ' ', $line) ?? $line);
            $line = preg_replace('/^[\p{So}\p{Sk}\x{FE0F}\x{200D}\s]+/u', '', $line) ?? $line;

            if (preg_match('/^[\p{P}\p{S}\s]*$/u', $line) || preg_match('/^(?:Generated with \[?Claude Code|Co-Authored-By:|Claude-Session:|Visual capture:|Yak-Outcome:|CI-FAILURE-OUTCOME:)/i', $line) || preg_match('#^https?://\S+$#i', $line)) {
                continue;
            }

            $closing = $line;
        }

        return $closing === null ? null : Str::limit($closing, self::CLOSING_LINE_LIMIT, '…');
    }

    /**
     * The recap for a person who comes back to a thread, or null when nothing new happened. A thread without shared
     * work, or an old task thread, has none and reads nothing. Without a stored position (a first visit) every
     * record counts and `since` and `afterSequence` stay null.
     *
     * @param  list<RunSummary>  $runs  the summaries the thread page already builds
     * @return array{since: ?string, afterSequence: ?int, items: list<RecapItem>, hasEarlier: bool}|null
     */
    public static function for(Thread $thread, User $viewer, array $runs): ?array
    {
        if ($thread->is_legacy || ! $thread->hasSharedWork()) {
            return null;
        }

        $position = self::position($thread, $viewer);

        if ($position === null) {
            return null;
        }

        $person = null;
        $resolver = function () use ($thread, &$person): Closure {
            return $person ??= PersonRefData::resolver($thread);
        };

        $items = [
            ...self::requestItems($viewer, $runs, $position['after'], $position['since'], $resolver),
            ...self::commentItems($thread, $viewer, $position['after']),
            ...self::noteItems($thread, $viewer, $position['after'], $resolver),
            ...self::decisionItems($thread, $position['after'], $resolver),
        ];

        if ($items === []) {
            return null;
        }

        usort($items, fn (array $left, array $right): int => [strtotime($left['at']), $left['kind'] !== 'request', $left['sequence']]
            <=> [strtotime($right['at']), $right['kind'] !== 'request', $right['sequence']]);
        $hasEarlier = count($items) > self::MAX_ITEMS;

        return [
            'since' => $position['since']?->toIso8601String(),
            'afterSequence' => $position['isFirstVisit'] ? null : $position['after'],
            'items' => array_slice($items, -self::MAX_ITEMS),
            'hasEarlier' => $hasEarlier,
        ];
    }

    /**
     * Where the viewer left, or null when the thread has nothing after it. A row written before positions were
     * stored places the viewer by the events stored up to the time they last looked.
     *
     * @return array{since: ?CarbonImmutable, after: int, isFirstVisit: bool}|null
     */
    private static function position(Thread $thread, User $viewer): ?array
    {
        $view = ThreadView::query()->where('user_id', $viewer->id)->where('thread_id', $thread->id)->first();

        if ($view === null) {
            $position = ['since' => null, 'after' => 0, 'isFirstVisit' => true];
        } else {
            $after = $view->last_read_sequence ?? (int) ThreadEvent::query()->where('thread_id', $thread->id)->where('created_at', '<=', $view->last_seen_at)->max('sequence');
            $position = ['since' => $view->last_seen_at, 'after' => $after, 'isFirstVisit' => false];
        }

        return (int) $thread->event_sequence > $position['after'] ? $position : null;
    }

    /**
     * The requests that started or ended after the viewer left. A run's summary ends where the next run starts, so
     * the run before a summary ends one event before it begins: that fixes whether a run started after the viewer left
     * without a query. A run that started earlier counts when it finished after the viewer's last look.
     *
     * A message someone wrote after the run it belongs to finished (the reply that restarts a failed task joins the
     * failed run), and a steer that reached the run while it worked, is its own item, so no message since the viewer
     * left goes unlisted.
     *
     * @param  list<RunSummary>  $runs
     * @param  Closure(): Closure  $resolver  gives the thread's person resolver, built once for the whole recap
     * @return list<RecapItem>
     */
    private static function requestItems(User $viewer, array $runs, int $after, ?CarbonImmutable $since, Closure $resolver): array
    {
        $startedAfter = [];

        foreach ($runs as $index => $run) {
            $startedAfter[$run['runId']] = $index === 0 ? $after === 0 : $runs[$index - 1]['afterSequence'] >= $after;
        }

        $candidates = array_values(array_filter($runs, fn (array $run): bool => $run['afterSequence'] > $after));

        if ($candidates === []) {
            return [];
        }

        $stored = TaskRun::query()->whereKey(array_column($candidates, 'runId'))->get(['id', 'turn_state', 'finished_at', 'started_at', 'last_result_event'])->keyBy('id');
        ['asked' => $asked, 'followUps' => $followUps, 'late' => $items] = self::askedTexts($stored, $viewer, $since, $resolver);

        foreach ($candidates as $summary) {
            $run = $stored->get((int) $summary['runId']);

            if ($run === null) {
                continue;
            }

            // Nobody asked for a turn that reads Yak's own text between threads: Yak followed up by itself.
            if (in_array($run->id, $followUps, true)) {
                $summary['requester'] = null;
            }

            $isNew = $startedAfter[$summary['runId']] || ($since !== null && $run->finished_at !== null && $run->finished_at->greaterThan($since));
            $text = $isNew ? self::requestText($viewer, $summary, $run, $asked[$run->id] ?? null) : null;
            $at = $run->finished_at ?? $run->started_at;

            if ($text !== null) {
                $items[] = ['kind' => 'request', 'at' => $at->toIso8601String(), 'person' => $summary['requester'], 'text' => $text, 'sequence' => $summary['afterSequence']];
            }
        }

        return $items;
    }

    /**
     * What each run was asked, in one query: the first line of the message that says what the run was asked
     * ({@see TurnRequester::requestMessageOf()}, so the queue bar and the recap name the same text), cut to
     * `REQUEST_LIMIT` characters. The words count only when the author of the run's Prompt row wrote them: the same
     * user id, or with no user id the same stored name and source. A message Yak wrote (a CI failure drained into a
     * person's turn), a message that shows as a card (a note set, a decision, answers, a review) and a reply written
     * after the run finished (the reply that restarts a failed task joins the failed run) give no text. The
     * `[Yak: ...]` line that Claude reads is never part of the stored text.
     *
     * The same pass lists each such late reply, and each steer that reached a run while it was working, by someone
     * other than the viewer, written after the viewer left, as a `message` item (its `sequence` is the stored message
     * id). Yak's own text and card messages never count.
     *
     * @param  Collection<int, TaskRun>  $stored  the runs keyed by id, with `finished_at`
     * @param  Closure(): Closure  $resolver  gives the thread's person resolver, built once for the whole recap
     * @return array{asked: array<int, string>, followUps: list<int>, late: list<RecapItem>} `followUps` are the runs that read Yak's own text between threads
     */
    private static function askedTexts(Collection $stored, User $viewer, ?CarbonImmutable $since, Closure $resolver): array
    {
        $asked = [];
        $followUps = [];
        $late = [];

        $groups = ThreadTurnMessage::query()
            ->whereIn('task_run_id', $stored->keys())
            ->orderBy('id')
            ->get(['id', 'task_run_id', 'kind', 'source', 'author_user_id', 'author_name', 'text', 'note_set', 'decision', 'answered_questions', 'review_feedback', 'created_at'])
            ->groupBy('task_run_id');

        foreach ($groups as $runId => $messages) {
            $prompt = $messages->first(fn (ThreadTurnMessage $message): bool => $message->kind === TurnMessageKind::Prompt);
            $finishedAt = $stored->get($runId)?->finished_at;

            if (TurnRequester::stackLineOf($messages) !== null) {
                $followUps[] = (int) $runId;
            }

            $message = TurnRequester::requestMessageOf($messages->reject(fn (ThreadTurnMessage $message): bool => $finishedAt !== null && $message->created_at?->greaterThan($finishedAt) === true)->values());

            $isAskedMessage = $message !== null && $prompt !== null && $message->author_user_id === $prompt->author_user_id
                && ($message->author_user_id !== null || ($message->author_name === $prompt->author_name && $message->source === $prompt->source))
                && ! self::showsAsCard($message);

            foreach ($messages as $reply) {
                if ($isAskedMessage && $reply->id === $message->id) {
                    continue;
                }

                $line = self::firstLine($reply);

                $isLate = $finishedAt !== null && $reply->created_at?->greaterThan($finishedAt) === true;

                if ($reply->created_at === null || ! ($isLate || $reply->kind === TurnMessageKind::Steer) || $line === null || self::showsAsCard($reply)
                    || in_array($reply->source, PendingSteeringMessage::INTERNAL_SOURCES, true)
                    || ($reply->author_user_id !== null && $reply->author_user_id === $viewer->id)
                    || ($since !== null && ! $reply->created_at->greaterThan($since))) {
                    continue;
                }

                $late[] = ['kind' => 'message', 'at' => $reply->created_at->toIso8601String(), 'person' => $resolver()(null, $reply->author_name, $reply->author_user_id), 'text' => 'wrote: “' . Str::limit($line, self::REQUEST_LIMIT, '…') . '”', 'sequence' => $reply->id];
            }

            $line = $isAskedMessage ? self::firstLine($message) : null;

            if ($line !== null) {
                $asked[$runId] = Str::limit($line, self::REQUEST_LIMIT, '…');
            }
        }

        return ['asked' => $asked, 'followUps' => $followUps, 'late' => $late];
    }

    private static function showsAsCard(ThreadTurnMessage $message): bool
    {
        return $message->note_set !== null || $message->decision !== null || $message->answered_questions !== null || $message->review_feedback !== null;
    }

    /**
     * The first line of a message's text with secrets redacted and the `[Yak: ...]` lines left out, or null without one.
     */
    private static function firstLine(ThreadTurnMessage $message): ?string
    {
        $lines = array_filter(array_map('trim', explode("\n", SecretRedactor::redact((string) $message->text))), fn (string $line): bool => $line !== '' && ! str_starts_with($line, '[Yak:'));
        $line = trim((string) preg_replace('/\s+/', ' ', (string) reset($lines)));

        return $line === '' ? null : $line;
    }

    /**
     * @param  RunSummary  $summary
     */
    private static function requestText(User $viewer, array $summary, TaskRun $run, ?string $asked): ?string
    {
        $closing = self::closingLine(is_array($run->last_result_event) ? (string) ($run->last_result_event['result'] ?? '') : null);
        $isActive = in_array($run->turn_state, ThreadTurns::ACTIVE_STATES, true);

        if ($summary['requester'] === null) {
            return match (true) {
                $isActive => 'is working on a follow-up.',
                $closing !== null && $run->turn_state === TurnState::Completed => "followed up: “{$closing}”",
                default => null,
            };
        }

        return ($asked === null ? 'asked' : "asked for “{$asked}”") . '. ' . match (true) {
            $isActive => 'Yak is working on it.',
            $run->turn_state === TurnState::Completed => $closing === null ? 'Done.' : "Yak: “{$closing}”",
            $run->turn_state === TurnState::Failed => 'The turn failed.',
            $summary['stoppedBy'] === null => 'Stopped.',
            $summary['stoppedBy']['id'] === $viewer->id => 'Stopped by you.',
            default => "Stopped by {$summary['stoppedBy']['firstName']}.",
        };
    }

    /**
     * The newest comments of other people after the viewer left, read from the stored comment events (the author is
     * frozen in their payload) that the comments table lists after the position.
     *
     * @return list<RecapItem>
     */
    private static function commentItems(Thread $thread, User $viewer, int $after): array
    {
        if ($thread->first_comment_at === null) {
            return [];
        }

        $events = ThreadEvent::query()
            ->where('thread_id', $thread->id)
            ->where('type', 'comment')
            ->whereIn('sequence', fn (Builder $query) => $query->select('event_sequence')->from('thread_comments')
                ->where('thread_id', $thread->id)
                ->where('event_sequence', '>', $after)
                ->where(fn (Builder $author) => $author->whereNull('author_user_id')->orWhere('author_user_id', '<>', $viewer->id)))
            ->orderByDesc('sequence')
            ->limit(self::MAX_ITEMS + 1)
            ->get(['sequence', 'payload', 'created_at']);

        return array_values($events->map(fn (ThreadEvent $event): array => [
            'kind' => 'comment',
            'at' => $event->created_at->toIso8601String(),
            'person' => $event->payload['author'] ?? null,
            'text' => 'commented: “' . self::excerpt((string) ($event->payload['html'] ?? '')) . '”',
            'sequence' => $event->sequence,
        ])->all());
    }

    /**
     * The open notes of other people after the viewer left: still ready, not yet sent. A thread that never had a note
     * reads nothing; otherwise one query lists them and the person comes from the stored author name and id (no colour
     * or picture, which would need the author's row).
     *
     * @param  Closure(): Closure  $resolver  gives the thread's person resolver, built once for the whole recap
     * @return list<RecapItem>
     */
    private static function noteItems(Thread $thread, User $viewer, int $after, Closure $resolver): array
    {
        if ($thread->last_note_number === 0) {
            return [];
        }

        $notes = ThreadNote::query()
            ->where('thread_id', $thread->id)
            ->where('state', NoteState::Ready)
            ->where('event_sequence', '>', $after)
            ->where(fn ($author) => $author->whereNull('author_user_id')->orWhere('author_user_id', '<>', $viewer->id))
            ->orderByDesc('event_sequence')
            ->limit(self::MAX_ITEMS + 1)
            ->get();

        $person = $resolver();

        return array_values($notes->map(fn (ThreadNote $note): array => [
            'kind' => 'note',
            'at' => $note->created_at->toIso8601String(),
            'person' => $person(null, $note->author_name, $note->author_user_id),
            'text' => 'left a note on ' . match ($note->surface) {
                NoteSurface::Code => basename($note->codeAnchor()['path']),
                NoteSurface::SharedFile => $note->sharedFileAnchor()['fileName'],
                NoteSurface::App => 'the running app',
                NoteSurface::ApiResponse => 'an API response',
            } . ': “' . Str::limit(SecretRedactor::redact(trim((string) preg_replace('/\s+/', ' ', $note->body))), self::EXCERPT_LIMIT, '…') . '”',
            'sequence' => (int) $note->event_sequence,
        ])->all());
    }

    /**
     * The decisions that changed after the viewer left, one item each, in the state they are in now: open, waiting
     * for a pick, or settled. One query lists them with the names of who decided and who picked, so the person comes
     * from stored names and ids (no colour or picture, which would need the users' rows).
     *
     * @param  Closure(): Closure  $resolver  gives the thread's person resolver, built once for the whole recap
     * @return list<RecapItem>
     */
    private static function decisionItems(Thread $thread, int $after, Closure $resolver): array
    {
        $decisions = ThreadDecision::query()
            ->select('thread_decisions.*', 'decider.name as decider_name', 'picker.name as picker_name', 'withdrawer.name as withdrawer_name')
            ->leftJoin('users as decider', 'decider.id', '=', 'thread_decisions.decided_by_user_id')
            ->leftJoin('users as picker', 'picker.id', '=', 'thread_decisions.picked_by_user_id')
            ->leftJoin('users as withdrawer', 'withdrawer.id', '=', 'thread_decisions.withdrawn_by_user_id')
            ->where('thread_decisions.thread_id', $thread->id)
            ->where('thread_decisions.event_sequence', '>', $after)
            ->orderByDesc('thread_decisions.event_sequence')
            ->limit(self::MAX_ITEMS + 1)
            ->get();

        if ($decisions->isEmpty()) {
            return [];
        }

        $person = $resolver();

        return array_values($decisions->map(function (ThreadDecision $decision) use ($person): array {
            $first = DecisionText::firstName($decision->first_name);
            $second = DecisionText::firstName($decision->second_name);
            $clash = DecisionText::clashTitle($decision->second_name, $decision->first_name);
            $isPick = $decision->pick !== null;

            [$who, $text] = match (true) {
                $decision->state === DecisionState::Open => [$person(null, $decision->raised_by_name, $decision->raised_by_user_id), "raised a decision: {$clash}."],
                $decision->state === DecisionState::Withdrawn => [$person(null, (string) $decision->getAttribute('withdrawer_name'), $decision->withdrawn_by_user_id), "withdrew the decision: {$clash}."],
                $decision->state === DecisionState::Variants && $decision->kind === 'choice' => [null, "is waiting for a pick: A, {$decision->titleOf(DecisionPick::A)}, or B, {$decision->titleOf(DecisionPick::B)}."],
                $decision->state === DecisionState::Variants => [null, "is waiting for a pick: variant A for {$first}, B for {$second}."],
                $decision->pick === DecisionPick::Mix => [$person(null, (string) $decision->getAttribute('picker_name'), $decision->picked_by_user_id), 'asked for a mix of the two variants.'],
                $isPick => [$person(null, (string) $decision->getAttribute('picker_name'), $decision->picked_by_user_id), 'picked ' . ($decision->titleOf($decision->pick) ?? strtoupper((string) $decision->pick->value)) . '.'],
                default => [$person(null, (string) $decision->getAttribute('decider_name'), $decision->decided_by_user_id), match ($decision->choice) {
                    DecisionChoice::First => "chose {$first}'s first.",
                    DecisionChoice::Second => "chose {$second}'s first.",
                    default => 'chose to build both.',
                }],
            };

            return [
                'kind' => 'decision',
                'at' => ($decision->withdrawn_at ?? $decision->picked_at ?? $decision->decided_at ?? $decision->created_at)->toIso8601String(),
                'person' => $who,
                'text' => $text,
                'sequence' => (int) $decision->event_sequence,
            ];
        })->all());
    }

    private static function excerpt(string $html): string
    {
        $text = preg_replace('/<(?:br|\/p|\/li|\/h[1-6]|\/div|\/blockquote)[^>]*>/i', "\n", $html) ?? $html;
        $lines = array_filter(array_map('trim', explode("\n", html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5))), fn (string $line): bool => $line !== '');

        return Str::limit(SecretRedactor::redact((string) reset($lines)), self::EXCERPT_LIMIT, '…');
    }
}
