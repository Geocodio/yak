<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\StepHoldKind;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Threads\YakToolRouter;

beforeEach(function () {
    freezeTestClock();
});

/**
 * @param  array<string, mixed>  $input
 */
function holdRewriteDescribe(Thread $thread, array $input): object
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'describe_held_step', $input));
}

it('fills the title, scope, result and source of an open hold', function () {
    $hold = StepHold::factory()->create(['tool_use_id' => 'toolu_1']);
    $newer = StepHold::factory()->create(['thread_id' => $hold->thread_id, 'tool_use_id' => 'toolu_2']);

    $result = holdRewriteDescribe($hold->thread, ['tool_use_id' => 'toolu_1', 'title' => 'Push the fix', 'similar_steps' => 'push to yak/fix-ci', 'result_said' => 'Push to main', 'source' => 'README.md']);

    expect($result->isError)->toBeFalse()->and($result->content)->toBe('ok');
    $hold->refresh();
    expect($hold->title)->toBe('Push the fix')
        ->and($hold->similar_scope)->toBe('push to yak/fix-ci')
        ->and($hold->result_said)->toBe('Push to main')
        ->and($hold->source)->toBe('README.md')
        ->and($newer->refresh()->similar_scope)->toBeNull();
});

it('falls back to the newest undescribed open hold for a missing or unknown id, and never to an answered one', function () {
    $hold = StepHold::factory()->create(['tool_use_id' => 'toolu_1']);
    $answered = StepHold::factory()->create(['thread_id' => $hold->thread_id, 'tool_use_id' => 'toolu_2', 'answer' => 'allow_once', 'answered_at' => now()]);

    expect(holdRewriteDescribe($hold->thread, ['tool_use_id' => 'toolu_2', 'title' => 'X', 'similar_steps' => 'y'])->isError)->toBeFalse()
        ->and($hold->refresh()->similar_scope)->toBe('y')
        ->and($answered->refresh()->title)->toBe('Publish the package');

    $newer = StepHold::factory()->create(['thread_id' => $hold->thread_id, 'tool_use_id' => 'toolu_3']);
    expect(holdRewriteDescribe($hold->thread, ['title' => 'Z', 'similar_steps' => 'z'])->isError)->toBeFalse()
        ->and($newer->refresh()->similar_scope)->toBe('z')
        ->and(ThreadEvent::query()->where('thread_id', $hold->thread_id)->where('type', 'hold')->count())->toBe(2);
});

it('answers an error when no hold is open', function () {
    $answered = StepHold::factory()->create(['tool_use_id' => 'toolu_2', 'answer' => 'allow_once', 'answered_at' => now()]);

    expect(holdRewriteDescribe($answered->thread, ['title' => 'X', 'similar_steps' => 'y'])->isError)->toBeTrue();
});

it('stores an empty optional field as null', function () {
    $hold = StepHold::factory()->create();

    holdRewriteDescribe($hold->thread, ['title' => 'X', 'similar_steps' => 'y', 'source' => '  ']);

    expect($hold->refresh()->source)->toBeNull();
});

it('is available in a public-repo thread', function () {
    $hold = StepHold::factory()->create(['tool_use_id' => 'toolu_1']);
    Thread::query()->whereKey($hold->thread_id)->update(['has_public_repo_limits' => true]);

    expect(holdRewriteDescribe($hold->thread->refresh(), ['tool_use_id' => 'toolu_1', 'title' => 'X', 'similar_steps' => 'y'])->isError)->toBeFalse();
});

it('asks for a title and similar steps as text', function (array $input) {
    $hold = StepHold::factory()->create();

    expect(holdRewriteDescribe($hold->thread, $input)->isError)->toBeTrue()
        ->and($hold->refresh()->similar_scope)->toBeNull();
})->with([
    'no title' => [['similar_steps' => 'y']],
    'blank similar steps' => [['title' => 'X', 'similar_steps' => '  ']],
    'a list' => [['title' => ['X'], 'similar_steps' => 'y']],
]);

it('only words a step: it answers nothing, changes no rule and reaches no other thread', function () {
    $hold = StepHold::factory()->create(['tool_use_id' => 'toolu_1', 'answerable_by' => 'writers']);
    $elsewhere = StepHold::factory()->create(['tool_use_id' => 'toolu_other']);

    holdRewriteDescribe($hold->thread, ['tool_use_id' => 'toolu_other', 'title' => 'X', 'similar_steps' => 'y', 'answer' => 'allow_once', 'answerable_by' => 'drivers', 'kind' => 'blocked']);

    expect($hold->refresh())->similar_scope->toBe('y')->answer->toBeNull()->answerable_by->toBe('writers')->kind->toBe(StepHoldKind::Held)
        ->and($elsewhere->refresh()->similar_scope)->toBeNull();
});

it('cuts every text to its limit', function () {
    $hold = StepHold::factory()->create();
    $long = str_repeat("\u{1F9F0}", 400);

    holdRewriteDescribe($hold->thread, ['title' => $long, 'similar_steps' => $long, 'result_said' => $long, 'source' => $long]);

    $hold->refresh();
    expect(mb_strlen($hold->title))->toBe(80)
        ->and(mb_strlen($hold->similar_scope))->toBe(200)
        ->and(mb_strlen($hold->result_said))->toBe(300)
        ->and(mb_strlen($hold->source))->toBe(120);
});
