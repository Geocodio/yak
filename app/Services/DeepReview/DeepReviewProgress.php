<?php

namespace App\Services\DeepReview;

use App\Models\PrReview;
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

    /** @var array<string, mixed> */
    private array $deep;

    private ?\DateTimeInterface $lastWriteAt = null;

    private bool $isDirty = false;

    private bool $hasLoggedFailure = false;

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
     * @param  array<string, mixed>  $line
     */
    public function observe(array $line): void
    {
        try {
            $this->reduce($line);

            if ($this->isDirty && ($this->lastWriteAt === null || now()->getTimestamp() - $this->lastWriteAt->getTimestamp() >= self::WRITE_INTERVAL_SECONDS)) {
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
            $this->deep['lead']['steps'] = min(self::MAX_COUNT, $this->deep['lead']['steps'] + 1);
            $this->isDirty = true;

            foreach ($this->contentBlocks($line) as $block) {
                if (($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) === 'Agent' && is_array($block['input'] ?? null)) {
                    $this->startAgent($block['id'] ?? null, $block['input']['subagent_type'] ?? null, $block['input']['prompt'] ?? null);
                }
            }
        } elseif ($type === 'assistant' && is_string($line['parent_tool_use_id'] ?? null)) {
            $index = $this->indexOf($line['parent_tool_use_id']);

            if ($index !== null) {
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

        try {
            DB::transaction(function (): void {
                $stored = DB::table('pr_reviews')->where('id', $this->review->getKey())->lockForUpdate()->value('pipeline');
                $pipeline = is_string($stored) ? (json_decode($stored, true) ?: []) : [];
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
