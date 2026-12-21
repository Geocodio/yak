<?php

use App\DataTransferObjects\YakToolCall;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Threads\YakToolRouter;

/**
 * @param  array<string, mixed>  $input
 */
function describeHeldStep(Thread $thread, array $input): object
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'describe_held_step', $input));
}

it('fills the title, scope, result and source of an open hold', function () {
    $hold = StepHold::factory()->create(['tool_use_id' => 'toolu_1']);

    $result = describeHeldStep($hold->thread, ['tool_use_id' => 'toolu_1', 'title' => 'Push the fix', 'similar_steps' => 'push to yak/fix-ci', 'result_said' => 'Push to main', 'source' => 'README.md']);

    expect($result->isError)->toBeFalse()->and($result->content)->toBe('ok');
    $hold->refresh();
    expect($hold->title)->toBe('Push the fix')
        ->and($hold->similar_scope)->toBe('push to yak/fix-ci')
        ->and($hold->result_said)->toBe('Push to main')
        ->and($hold->source)->toBe('README.md');
});

it('falls back to the newest undescribed open hold for a missing or unknown id, and never to an answered one', function () {
    $hold = StepHold::factory()->create(['tool_use_id' => 'toolu_1']);
    $answered = StepHold::factory()->create(['thread_id' => $hold->thread_id, 'tool_use_id' => 'toolu_2', 'answer' => 'allow_once', 'answered_at' => now()]);

    expect(describeHeldStep($hold->thread, ['tool_use_id' => 'toolu_2', 'title' => 'X', 'similar_steps' => 'y'])->isError)->toBeFalse()
        ->and($hold->refresh()->similar_scope)->toBe('y')
        ->and($answered->refresh()->title)->toBe('Publish the package');

    $newer = StepHold::factory()->create(['thread_id' => $hold->thread_id, 'tool_use_id' => 'toolu_3']);
    expect(describeHeldStep($hold->thread, ['title' => 'Z', 'similar_steps' => 'z'])->isError)->toBeFalse()
        ->and($newer->refresh()->similar_scope)->toBe('z')
        ->and(ThreadEvent::query()->where('thread_id', $hold->thread_id)->where('type', 'hold')->count())->toBe(2);
});

it('answers an error when no hold is open', function () {
    $answered = StepHold::factory()->create(['tool_use_id' => 'toolu_2', 'answer' => 'allow_once', 'answered_at' => now()]);

    expect(describeHeldStep($answered->thread, ['title' => 'X', 'similar_steps' => 'y'])->isError)->toBeTrue();
});

it('trims fields to their limits and stores empty optional fields as null', function () {
    $hold = StepHold::factory()->create(['tool_use_id' => 'toolu_1']);

    describeHeldStep($hold->thread, ['tool_use_id' => 'toolu_1', 'title' => str_repeat('t', 100), 'similar_steps' => str_repeat('s', 250), 'result_said' => str_repeat('r', 400), 'source' => '  ']);

    $hold->refresh();
    expect(mb_strlen($hold->title))->toBe(80)->and(mb_strlen($hold->similar_scope))->toBe(200)->and(mb_strlen($hold->result_said))->toBe(300)->and($hold->source)->toBeNull();
});

it('is available in a public-repo thread', function () {
    $hold = StepHold::factory()->create(['tool_use_id' => 'toolu_1']);
    Thread::query()->whereKey($hold->thread_id)->update(['has_public_repo_limits' => true]);

    expect(describeHeldStep($hold->thread->refresh(), ['tool_use_id' => 'toolu_1', 'title' => 'X', 'similar_steps' => 'y'])->isError)->toBeFalse();
});
