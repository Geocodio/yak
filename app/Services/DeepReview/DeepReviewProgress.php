<?php

namespace App\Services\DeepReview;

use App\Models\PrReview;
use App\Support\ModelText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Follows a deep review run through its agent stream and keeps the result in
 * the `deep` key of `pr_reviews.pipeline`. Everything read from the stream is
 * untrusted display data: names are whitelisted, strings and counts are capped,
 * and a failure while tracking is logged once and never reaches the review.
 */
class DeepReviewProgress
{
    private const MAX_AGENTS = 40;

    private const MAX_NAME_LENGTH = 40;

    private const MAX_ID_LENGTH = 120;

    private const MAX_COUNT = 100000;

    private const WRITE_INTERVAL_SECONDS = 5;

    private const MAX_CANDIDATES = 60;

    private const MAX_FILE_LENGTH = 300;

    private const MAX_CLAIM_LENGTH = 200;

    /** @var array<string, mixed> */
    private array $deep;

    private ?\DateTimeInterface $lastWriteAt = null;

    private bool $isDirty = false;

    private bool $mustWrite = false;

    private bool $hasLoggedFailure = false;

    /** @var array<string, array<string, array{input: int, output: int, cache_read: int, cache_creation: int}>> */
    private array $partUsage = [];

    /** @var array<string, true> */
    private array $seenMessageIds = [];

    public function __construct(
        private readonly PrReview $review,
        string $leadModel,
        int $leadStepLimit,
        private readonly int $specialistStepLimit,
    ) {
        $this->deep = [
            'state' => 'running',
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
            'failure' => null,
            'cost_usd' => null,
            'lead' => ['model' => mb_substr($leadModel, 0, 80), 'steps' => 0, 'step_limit' => $leadStepLimit],
            'agents' => [],
            'merge' => ['state' => 'waiting', 'candidates' => null],
            'prove' => ['state' => 'waiting', 'total' => null, 'current' => null, 'candidates' => []],
        ];

        $this->write();
    }

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return $this->deep;
    }

    /**
     * Tokens per part of the review (a specialist's name, or the lead's
     * `planning`, `merge` or `proving` phase), then per model.
     *
     * @return array<string, array<string, array{input: int, output: int, cache_read: int, cache_creation: int}>>
     */
    public function partUsage(): array
    {
        return $this->partUsage;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public function observe(array $line): void
    {
        try {
            $this->reduce($line);

            if ($this->mustWrite || ($this->isDirty && ($this->lastWriteAt === null || now()->getTimestamp() - $this->lastWriteAt->getTimestamp() >= self::WRITE_INTERVAL_SECONDS))) {
                $this->write();
            }
        } catch (\Throwable $exception) {
            $this->logOnce($exception);
        }
    }

    public function finish(string $state, ?string $failure = null, ?float $costUsd = null): void
    {
        try {
            foreach ($this->deep['agents'] as $index => $agent) {
                if ($agent['state'] === 'running') {
                    $this->deep['agents'][$index]['state'] = 'failed';
                    $this->deep['agents'][$index]['finished_at'] = now()->toIso8601String();
                }
            }

            if ($state === 'done') {
                $this->deep['merge']['state'] = 'done';
                $this->deep['prove']['state'] = 'done';
            }

            $this->deep['state'] = $state === 'done' ? 'done' : 'failed';
            $this->deep['finished_at'] = now()->toIso8601String();
            $this->deep['failure'] = $failure === null ? null : mb_substr($failure, 0, 300);
            $this->deep['cost_usd'] = $costUsd;
            $this->write();
        } catch (\Throwable $exception) {
            $this->logOnce($exception);
        }
    }

    /**
     * Removes the stored deep state, for a run that goes back to waiting.
     */
    public function discard(): void
    {
        try {
            DB::transaction(function (): void {
                $stored = DB::table('pr_reviews')->where('id', $this->review->getKey())->lockForUpdate()->value('pipeline');
                if (! is_string($stored)) {
                    return;
                }

                $pipeline = json_decode($stored, true) ?: [];
                unset($pipeline['deep']);

                DB::table('pr_reviews')->where('id', $this->review->getKey())->update(['pipeline' => json_encode($pipeline, JSON_THROW_ON_ERROR)]);
            });
        } catch (\Throwable $exception) {
            $this->logOnce($exception);
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function reduce(array $line): void
    {
        $type = $line['type'] ?? null;
        $isLeadLine = ! isset($line['parent_tool_use_id']) && ! isset($line['agent_id']);

        if ($type === 'system' && ($line['subtype'] ?? null) === 'task_started') {
            $this->startAgent($line['tool_use_id'] ?? null, $line['subagent_type'] ?? null, $line['prompt'] ?? null);
        } elseif ($type === 'system' && ($line['subtype'] ?? null) === 'task_notification') {
            $usage = is_array($line['usage'] ?? null) ? $line['usage'] : [];
            $this->endAgent($line['tool_use_id'] ?? null, ($line['status'] ?? null) === 'completed' ? 'done' : 'failed', $usage['tool_uses'] ?? null);
        } elseif ($type === 'assistant' && $isLeadLine) {
            $this->addUsage($line, $this->deep['prove']['state'] !== 'waiting' ? 'proving' : ($this->deep['agents'] !== [] ? 'merge' : 'planning'));
            $this->deep['lead']['steps'] = min(self::MAX_COUNT, $this->deep['lead']['steps'] + 1);
            $this->isDirty = true;

            foreach ($this->contentBlocks($line) as $block) {
                if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                    $this->readMarkers($block['text']);
                } elseif (($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) === 'Agent' && is_array($block['input'] ?? null)) {
                    $this->startAgent($block['id'] ?? null, $block['input']['subagent_type'] ?? null, $block['input']['prompt'] ?? null);
                }
            }

            $this->endMergeOnFirstProofCall($line);
        } elseif ($type === 'assistant' && is_string($line['parent_tool_use_id'] ?? null)) {
            $index = $this->indexOf($line['parent_tool_use_id']);

            if ($index !== null) {
                $this->addUsage($line, $this->deep['agents'][$index]['name']);
                $this->deep['agents'][$index]['steps'] = min(self::MAX_COUNT, $this->deep['agents'][$index]['steps'] + 1);
                $this->isDirty = true;
            }
        } elseif ($type === 'user' && $isLeadLine) {
            foreach ($this->contentBlocks($line) as $block) {
                if (($block['type'] ?? null) === 'tool_result') {
                    $this->endAgent($block['tool_use_id'] ?? null, ($block['is_error'] ?? false) === true ? 'failed' : 'done', null);
                }
            }
        }
    }

    /**
     * The CLI repeats a message's usage on every content block it streams,
     * so a message counts once, by its id.
     *
     * @param  array<string, mixed>  $line
     */
    private function addUsage(array $line, string $part): void
    {
        $message = is_array($line['message'] ?? null) ? $line['message'] : [];
        $id = $message['id'] ?? null;
        $model = $message['model'] ?? null;
        $usage = $message['usage'] ?? null;

        if (! is_string($id) || isset($this->seenMessageIds[$id]) || ! is_string($model) || preg_match('/^[a-z0-9.-]{1,80}$/', $model) !== 1 || ! is_array($usage)) {
            return;
        }

        $this->seenMessageIds[$id] = true;
        $tokens = $this->partUsage[$part][$model] ?? ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_creation' => 0];

        foreach (['input' => 'input_tokens', 'output' => 'output_tokens', 'cache_read' => 'cache_read_input_tokens', 'cache_creation' => 'cache_creation_input_tokens'] as $key => $field) {
            $tokens[$key] += is_int($usage[$field] ?? null) ? max(0, $usage[$field]) : 0;
        }

        $this->partUsage[$part][$model] = $tokens;
    }

    /**
     * Without markers, the first tool call of the lead that is not a specialist
     * dispatch, once every specialist has ended, means the proofs have begun.
     *
     * @param  array<string, mixed>  $line
     */
    private function endMergeOnFirstProofCall(array $line): void
    {
        if ($this->deep['merge']['state'] !== 'running') {
            return;
        }

        foreach ($this->contentBlocks($line) as $block) {
            if (($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) !== 'Agent') {
                $this->deep['merge']['state'] = 'done';
                $this->deep['prove']['state'] = 'running';
                $this->mustWrite = true;

                return;
            }
        }
    }

    /**
     * Progress markers the lead writes as whole lines of text. A line that
     * does not match one form exactly is ignored.
     */
    private function readMarkers(string $text): void
    {
        $lines = preg_split('/\R/u', $text);

        foreach ($lines === false ? [] : $lines as $rawLine) {
            $marker = trim($rawLine);

            if (! str_starts_with($marker, '[[yak:') || ! str_ends_with($marker, ']]')) {
                continue;
            }

            if (preg_match('/^\[\[yak:candidates (\d{1,3})\]\]$/', $marker, $matches) === 1) {
                $this->markCandidates((int) $matches[1]);
            } elseif (preg_match('/^\[\[yak:candidate (\d{1,3}) \| (must_fix|should_fix|consider) \| ([^|]{1,' . self::MAX_FILE_LENGTH . '}) \| (.+)\]\]$/su', $marker, $matches) === 1) {
                $this->markCandidate((int) $matches[1], $matches[2], $matches[3], $matches[4]);
            } elseif (preg_match('/^\[\[yak:proving (\d{1,3})\]\]$/', $marker, $matches) === 1 && $this->isCandidateNumber((int) $matches[1])) {
                $this->deep['prove']['current'] = (int) $matches[1];
                $this->mustWrite = true;
            } elseif (preg_match('/^\[\[yak:proved (\d{1,3}) (reproduced|traced|refuted|unproven)\]\]$/', $marker, $matches) === 1 && $this->isCandidateNumber((int) $matches[1])) {
                $this->markProved((int) $matches[1], $matches[2]);
            }
        }
    }

    private function isCandidateNumber(int $number): bool
    {
        return $this->deep['prove']['total'] !== null && $number >= 1 && $number <= $this->deep['prove']['total'];
    }

    private function markCandidates(int $total): void
    {
        if ($total < 1 || $total > self::MAX_CANDIDATES || $this->deep['prove']['total'] !== null) {
            return;
        }

        $this->deep['merge'] = ['state' => 'done', 'candidates' => $total];
        $this->deep['prove']['total'] = $total;
        $this->deep['prove']['state'] = 'running';
        $this->mustWrite = true;
    }

    private function markCandidate(int $number, string $severity, string $location, string $claim): void
    {
        if (! $this->isCandidateNumber($number)) {
            return;
        }

        $file = trim($location);
        $line = null;

        if (preg_match('/^(.+):(\d{1,6})$/', $file, $matches) === 1) {
            $file = $matches[1];
            $line = (int) $matches[2];
        }

        $file = ModelText::plain($file);
        $claim = ModelText::plain(mb_substr($claim, 0, self::MAX_CLAIM_LENGTH));

        if ($file === '' || $claim === '') {
            return;
        }

        $index = $this->candidateIndex($number);
        $outcome = $index === null ? null : $this->deep['prove']['candidates'][$index]['outcome'];
        $this->putCandidate(['n' => $number, 'severity' => $severity, 'file' => $file, 'line' => $line, 'claim' => $claim, 'outcome' => $outcome]);
        $this->isDirty = true;
    }

    private function markProved(int $number, string $outcome): void
    {
        $index = $this->candidateIndex($number);

        if ($index !== null) {
            $this->putCandidate([...$this->deep['prove']['candidates'][$index], 'outcome' => $outcome]);
        }

        if ($this->deep['prove']['current'] === $number) {
            $this->deep['prove']['current'] = null;
        }

        $this->mustWrite = true;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function putCandidate(array $row): void
    {
        $index = $this->candidateIndex((int) $row['n']);
        $rows = $this->deep['prove']['candidates'];

        if ($index === null) {
            $rows[] = $row;
        } else {
            $rows[$index] = $row;
        }

        usort($rows, fn (array $left, array $right): int => $left['n'] <=> $right['n']);
        $this->deep['prove']['candidates'] = $rows;
    }

    private function candidateIndex(int $number): ?int
    {
        foreach ($this->deep['prove']['candidates'] as $index => $row) {
            if ($row['n'] === $number) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return list<array<string, mixed>>
     */
    private function contentBlocks(array $line): array
    {
        $content = $line['message']['content'] ?? null;

        return is_array($content) ? array_values(array_filter($content, is_array(...))) : [];
    }

    private function startAgent(mixed $id, mixed $subagentType, mixed $prompt): void
    {
        if (! is_string($id) || $id === '' || strlen($id) > self::MAX_ID_LENGTH || ! is_string($subagentType) || ! str_starts_with($subagentType, 'review-')) {
            return;
        }

        $name = substr($subagentType, strlen('review-'));

        if (preg_match('/^[a-z0-9_-]{1,' . self::MAX_NAME_LENGTH . '}$/', $name) !== 1
            || $this->indexOf($id) !== null
            || count($this->deep['agents']) >= self::MAX_AGENTS) {
            return;
        }

        $run = is_string($prompt) && preg_match('/^Run (\d{1,3}) of \d{1,3}\b/', $prompt, $matches) === 1
            ? (int) $matches[1]
            : count(array_filter($this->deep['agents'], fn (array $agent): bool => $agent['name'] === $name)) + 1;

        $this->deep['agents'][] = [
            'id' => $id,
            'name' => $name,
            'run' => $run,
            'state' => 'running',
            'steps' => 0,
            'step_limit' => $this->specialistStepLimit,
            'tool_uses' => 0,
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
        ];
        $this->syncMerge();
        $this->write();
    }

    private function endAgent(mixed $id, string $state, mixed $toolUses): void
    {
        $index = is_string($id) ? $this->indexOf($id) : null;

        if ($index === null || $this->deep['agents'][$index]['state'] !== 'running') {
            return;
        }

        $this->deep['agents'][$index]['state'] = $state;
        $this->deep['agents'][$index]['finished_at'] = now()->toIso8601String();

        if (is_int($toolUses) || (is_string($toolUses) && ctype_digit($toolUses))) {
            $this->deep['agents'][$index]['tool_uses'] = min(self::MAX_COUNT, (int) $toolUses);
        }

        $this->syncMerge();
        $this->write();
    }

    /**
     * The merge step runs once every specialist that started has ended.
     */
    private function syncMerge(): void
    {
        if ($this->deep['merge']['state'] === 'done') {
            return;
        }

        $agents = $this->deep['agents'];
        $this->deep['merge']['state'] = $agents !== [] && array_filter($agents, fn (array $agent): bool => $agent['state'] === 'running') === [] ? 'running' : 'waiting';
    }

    private function indexOf(string $id): ?int
    {
        foreach ($this->deep['agents'] as $index => $agent) {
            if ($agent['id'] === $id) {
                return $index;
            }
        }

        return null;
    }

    private function write(): void
    {
        $this->lastWriteAt = now();
        $this->isDirty = false;
        $this->mustWrite = false;

        try {
            DB::transaction(function (): void {
                $stored = DB::table('pr_reviews')->where('id', $this->review->getKey())->lockForUpdate()->value('pipeline');
                if (! is_string($stored)) {
                    return;
                }

                $pipeline = json_decode($stored, true) ?: [];
                $pipeline['deep'] = $this->deep;

                DB::table('pr_reviews')->where('id', $this->review->getKey())->update(['pipeline' => json_encode($pipeline, JSON_THROW_ON_ERROR)]);
            });
        } catch (\Throwable $exception) {
            $this->logOnce($exception);
        }
    }

    private function logOnce(\Throwable $exception): void
    {
        if (! $this->hasLoggedFailure) {
            $this->hasLoggedFailure = true;
            Log::warning('Deep review progress could not be tracked', ['error' => $exception->getMessage()]);
        }
    }
}
