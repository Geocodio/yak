<?php

use App\Enums\ThreadVisibility;
use App\Enums\ToolSource;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;

function callerOf(?User $person, ?Thread $thread = null): ToolCaller
{
    return new ToolCaller($person, $thread, ToolSource::Thread);
}

function refusalOf(Closure $action): string
{
    try {
        $action();
    } catch (ToolRefused $refusal) {
        return $refusal->getMessage();
    }

    return '';
}

beforeEach(function () {
    $this->priya = User::factory()->create();
    $this->sam = User::factory()->create();
    $this->secret = Thread::factory()->private($this->priya)->create();
});

it('gives the same sentence for a private thread and an unknown id', function () {
    $hidden = refusalOf(fn () => ThreadTarget::view(callerOf($this->sam), $this->secret->public_id));
    $unknown = refusalOf(fn () => ThreadTarget::view(callerOf($this->sam), 'nope'));

    expect($hidden)->not->toBe('')->and($hidden)->toBe($unknown)
        ->and(ThreadTarget::view(callerOf($this->priya), $this->secret->public_id)->is($this->secret))->toBeTrue();
});

it('refuses to drive when no person is behind the call', function () {
    $team = Thread::factory()->create();

    expect(refusalOf(fn () => ThreadTarget::drive(callerOf(null), $team->public_id)))->toContain('No person')
        ->and(ThreadTarget::drive(callerOf($this->sam), $team->public_id)->is($team))->toBeTrue();
});

it('refuses to read a private thread when a reader of the calling thread cannot see it', function () {
    $current = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id]);

    expect(ThreadTarget::read(callerOf($this->priya, $current), $this->secret->public_id)->is($this->secret))->toBeTrue();

    ThreadShare::query()->create(['thread_id' => $current->id, 'user_id' => $this->sam->id]);

    expect(refusalOf(fn () => ThreadTarget::read(callerOf($this->priya, $current->fresh()), $this->secret->public_id)))->toBe(ThreadTarget::NOT_FOUND);
});

it('lets a local session read a private thread only for a person who can see it', function () {
    expect(ThreadTarget::read(callerOf($this->priya), $this->secret->public_id)->is($this->secret))->toBeTrue()
        ->and(refusalOf(fn () => ThreadTarget::read(callerOf($this->sam), $this->secret->public_id)))->toBe(ThreadTarget::NOT_FOUND);
});
