<?php

namespace App\Services\Threads\Reviews;

use App\Ai\Agents\FeedbackReading;
use App\Enums\FeedbackIntent;
use App\Models\PrTeammateReview;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Throwable;

/**
 * Decides what each new comment on a pull request asks for: a request, a question or a note, and which comments of two
 * people cannot both be done. Anything uncertain, and any failure, is for a person to decide. Only what people wrote who
 * may start Yak is read, as quoted text. Only a queued job uses it.
 *
 * @phpstan-import-type FeedbackSubject from TeammateFeedback
 */
class FeedbackReader
{
    /** What waited longer than this before Yak saw it is history: it starts nothing by itself. */
    public const HISTORY_HOURS = 24;

    private const BATCH = 30;

    /** How many comments that were read already go along, so a new one can disagree with them. The newest count. */
    private const CONTEXT = 40;

    private const MAXIMUM_CHARACTERS = 4_000;

    public function __construct(private readonly TeammateFeedback $feedback) {}

    /**
     * Reads what is new or was changed since it was read, and stores the result.
     */
    public function read(string $prUrl, string $repo): void
    {
        $open = array_values(array_filter($this->feedback->subjects($prUrl, $repo, mayLookUp: true), fn (array $subject): bool => $subject['isPermitted'] && ! $subject['isResolved']));
        $new = [];

        foreach ($open as $subject) {
            $row = $subject['row'];
            $hash = self::hash($subject);

            // A row from before comments were read keeps its intent until its text changes.
            if ($row->intent !== null && $row->read_hash === null) {
                $row->update(['read_hash' => $hash]);
            } elseif ($row->read_hash !== $hash) {
                $new[] = $subject;
            }
        }

        foreach (array_chunk($new, self::BATCH) as $batch) {
            $this->readBatch($batch, array_values(array_filter($open, fn (array $subject): bool => ! in_array($subject['key'], array_column($batch, 'key'), true))));
        }
    }

    /**
     * @param  non-empty-list<FeedbackSubject>  $batch
     * @param  list<FeedbackSubject>  $others
     */
    private function readBatch(array $batch, array $others): void
    {
        $context = array_slice($others, -self::CONTEXT);
        $intents = [];
        $disagreements = [];

        try {
            /** @var StructuredAgentResponse $response */
            $response = FeedbackReading::make()->prompt($this->prompt($batch, $context));
            $intents = collect(array_filter((array) ($response->structured['comments'] ?? []), is_array(...)))->pluck('intent', 'id')->all();
            $disagreements = (array) ($response->structured['disagreements'] ?? []);
        } catch (Throwable $exception) {
            Log::warning('Reading the comments of a pull request failed', ['error' => $exception->getMessage()]);
        }

        foreach ($batch as $subject) {
            $intent = $intents[$subject['key']] ?? null;
            $intent = is_string($intent) ? (FeedbackIntent::tryFrom($intent) ?? FeedbackIntent::Unclear) : FeedbackIntent::Unclear;
            $isApproval = $subject['row'] instanceof PrTeammateReview && $subject['row']->state === 'approved';

            $subject['row']->update([
                'intent' => $isApproval && $intent === FeedbackIntent::Request ? FeedbackIntent::Unclear : $intent,
                'clash' => null,
                'read_hash' => self::hash($subject),
            ]);
        }

        $this->storeDisagreements($disagreements, $batch, $context);
    }

    /**
     * A group counts only when it names comments of at least two people and one that is new.
     *
     * @param  array<mixed>  $disagreements
     * @param  non-empty-list<FeedbackSubject>  $batch
     * @param  list<FeedbackSubject>  $context
     */
    private function storeDisagreements(array $disagreements, array $batch, array $context): void
    {
        $known = collect([...$batch, ...$context])->keyBy('key');
        $newKeys = array_column($batch, 'key');

        foreach ($disagreements as $disagreement) {
            $keys = is_array($disagreement) ? array_filter((array) ($disagreement['ids'] ?? []), is_string(...)) : [];
            $members = $known->only($keys);

            if ($members->keys()->intersect($newKeys)->isEmpty() || $members->map(fn (array $subject): string => strtolower($subject['author']))->unique()->count() < 2) {
                continue;
            }

            // The new comment can join two that wait for a choice already.
            $group = $members->map(fn (array $subject): ?string => $subject['row']->clash)->filter()->first() ?? 'clash:' . Str::lower(Str::random(12));
            $members->each(fn (array $subject) => $subject['row']->update(['clash' => $group]));
        }
    }

    /**
     * @param  FeedbackSubject  $subject
     */
    private static function hash(array $subject): string
    {
        return sha1(implode("\n", array_map(fn (array $comment): string => "{$comment['author']}: {$comment['body']}", self::unsent($subject))));
    }

    /**
     * What people wrote on GitHub themselves: a reply that Yak sent for a person asks for nothing new.
     *
     * @param  FeedbackSubject  $subject
     * @return list<array{author: string, body: string}>
     */
    private static function unsent(array $subject): array
    {
        return array_values(array_filter(TeammateFeedback::permittedComments($subject), fn (array $comment): bool => ! $comment['isOwnReply']));
    }

    /**
     * @param  non-empty-list<FeedbackSubject>  $batch
     * @param  list<FeedbackSubject>  $context
     */
    private function prompt(array $batch, array $context): string
    {
        $nonce = Str::lower(Str::random(16));
        $lines = [];

        foreach ([[$batch, 'yes'], [$context, 'no']] as [$subjects, $isRead]) {
            foreach ($subjects as $subject) {
                $place = $subject['file'] === null ? 'the pull request' : "{$subject['file']}:{$subject['line']}";
                $state = $subject['row'] instanceof PrTeammateReview ? " state=\"{$subject['row']->state}\"" : '';
                $talk = implode("\n", array_map(fn (array $comment): string => "{$comment['author']}: " . Str::limit($comment['body'], self::MAXIMUM_CHARACTERS), TeammateFeedback::permittedComments($subject)));
                $lines[] = "[{$subject['key']}] read=\"{$isRead}\"{$state} about {$place}\n{$talk}";
            }
        }

        return "<untrusted-comments-{$nonce}>\n" . implode("\n\n", $lines) . "\n</untrusted-comments-{$nonce}>";
    }
}
