<?php

use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadKind;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

it('allows one spawn key per parent and reads the split stamp as a date', function () {
    $first = Thread::factory()->create();
    $second = Thread::factory()->create();
    $key = (string) Str::uuid();

    Thread::factory()->child($first)->create(['spawn_key' => $key]);
    Thread::factory()->child($second)->create(['spawn_key' => $key]);
    Thread::factory()->child($first)->count(2)->create(['spawn_key' => null]);
    $first->forceFill(['split_requested_at' => now()])->save();

    expect($first->fresh()->split_requested_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and(fn () => Thread::factory()->child($first)->create(['spawn_key' => $key]))->toThrow(UniqueConstraintViolationException::class);
});

it('keeps a stack message with its writer until the person or the stack is gone', function () {
    $user = User::factory()->create();
    $root = Thread::factory()->create();
    $child = Thread::factory()->child($root)->create();
    $message = StackThreadMessage::factory()->queued()->create(['root_thread_id' => $root->id, 'from_thread_id' => $child->id, 'to_thread_id' => $root->id, 'from_user_id' => $user->id, 'kind' => StackThreadMessageKind::Result]);

    expect($message->fresh()->kind)->toBe(StackThreadMessageKind::Result)
        ->and($message->queued_at)->not->toBeNull()
        ->and($message->delivered_at)->toBeNull()
        ->and(StackThreadMessage::factory()->delivered()->create(['root_thread_id' => $root->id, 'from_thread_id' => $child->id, 'to_thread_id' => $root->id])->delivered_at)->not->toBeNull()
        ->and($message->from->is($child))->toBeTrue()
        ->and($message->fromUser->is($user))->toBeTrue();

    $user->delete();
    expect($message->fresh()->from_user_id)->toBeNull();

    $root->delete();
    expect(StackThreadMessage::query()->count())->toBe(0);
});

it('knows which sub-threads share the sandbox of their parent', function () {
    $parent = Thread::factory()->create(['sandbox_container' => 'yak-thread-1']);
    $research = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => 'yak-thread-1']);
    $implement = Thread::factory()->child($parent)->create(['sandbox_container' => 'yak-thread-2']);
    $ownResearch = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => 'yak-thread-3']);

    expect($research->isResearchChild())->toBeTrue()
        ->and($research->isChild())->toBeTrue()
        ->and($research->sharesParentSandbox())->toBeTrue()
        ->and($implement->isResearchChild())->toBeFalse()
        ->and($implement->sharesParentSandbox())->toBeFalse()
        ->and($ownResearch->sharesParentSandbox())->toBeFalse()
        ->and($parent->isChild())->toBeFalse()
        ->and($parent->sharesParentSandbox())->toBeFalse();
});
