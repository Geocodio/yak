<?php

namespace App\Services\Threads\Holds;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\StepHold;
use App\Models\Thread;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Str;

/**
 * Serves `describe_held_step`: Claude names a held step and the similar steps the person may allow. It writes one row
 * and calls no outside service.
 */
class HoldsToolRouter implements YakToolRouter
{
    public function __construct(private readonly YakToolRouter $inner) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        return $call->tool === 'describe_held_step' ? $this->describe($thread, $call->input) : $this->inner->handle($thread, $call);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function describe(Thread $thread, array $input): YakToolResult
    {
        $toolUseId = $input['tool_use_id'] ?? null;
        $title = self::text($input['title'] ?? null, 80);
        $scope = self::text($input['similar_steps'] ?? null, 200);

        if (! is_string($toolUseId) || $title === null || $scope === null) {
            return new YakToolResult(true, 'Give tool_use_id, a title and similar_steps, all as text.');
        }

        $hold = StepHold::query()->where('thread_id', $thread->id)->where('tool_use_id', $toolUseId)->whereNull('answer')->first();

        if ($hold === null) {
            return new YakToolResult(true, 'No held step with that tool_use_id is waiting in this thread.');
        }

        $hold->update([
            'title' => $title,
            'similar_scope' => $scope,
            'result_said' => self::text($input['result_said'] ?? null, 300),
            'source' => self::text($input['source'] ?? null, 120),
        ]);

        return new YakToolResult(false, 'ok');
    }

    private static function text(mixed $value, int $limit): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : Str::limit($text, $limit, '');
    }
}
