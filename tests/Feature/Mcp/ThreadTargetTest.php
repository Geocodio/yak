<?php

use App\Enums\ToolSource;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;

function mcpTargetRefusal(Closure $action): string
{
    try {
        $action();
    } catch (ToolRefused $refusal) {
        return $refusal->getMessage();
    }

    return '';
}

it('views, drives and reads a thread only for who may, with one sentence for hidden and unknown ids', function () {
    $priya = User::factory()->create();
    $sam = User::factory()->create();
    $secret = Thread::factory()->private($priya)->create();
    $current = Thread::factory()->private($priya)->create();
    $team = Thread::factory()->create();
    $as = fn (?User $person, ?Thread $from = null): ToolCaller => new ToolCaller($person, $from, ToolSource::Thread);

    $hidden = mcpTargetRefusal(fn () => ThreadTarget::view($as($sam), $secret->public_id));
    expect($hidden)->not->toBe('')
        ->and(mcpTargetRefusal(fn () => ThreadTarget::view($as($sam), 'nope')))->toBe($hidden)
        ->and(ThreadTarget::view($as($priya), $secret->public_id)->is($secret))->toBeTrue()
        ->and(mcpTargetRefusal(fn () => ThreadTarget::drive($as(null), $team->public_id)))->toContain('No person')
        ->and(ThreadTarget::drive($as($sam), $team->public_id)->is($team))->toBeTrue()
        // A local session, with no calling thread.
        ->and(ThreadTarget::read($as($priya), $secret->public_id)->is($secret))->toBeTrue()
        ->and(mcpTargetRefusal(fn () => ThreadTarget::read($as($sam), $secret->public_id)))->toBe(ThreadTarget::NOT_FOUND)
        ->and(ThreadTarget::read($as($priya, $current), $secret->public_id)->is($secret))->toBeTrue();

    // Once someone else can read the calling thread, the private text may no longer go into it.
    ThreadShare::query()->create(['thread_id' => $current->id, 'user_id' => $sam->id]);

    expect(mcpTargetRefusal(fn () => ThreadTarget::read($as($priya, $current->fresh()), $secret->public_id)))->toBe(ThreadTarget::NOT_FOUND);
});
