<?php

use App\Models\Thread;
use App\Models\ThreadShare;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Validation\ValidationException;

it('asks for an acknowledgement for every thread that the whole team cannot see', function (): void {
    $team = Thread::factory()->create();
    $private = Thread::factory()->private()->create();
    $child = Thread::factory()->create(['parent_thread_id' => $private->id, 'root_thread_id' => $private->id]);
    $shared = Thread::factory()->private()->create();
    ThreadShare::factory()->create(['thread_id' => $shared->id]);

    expect(ThreadPublishGuard::requiresAcknowledgement($team))->toBeFalse()
        ->and(ThreadPublishGuard::requiresAcknowledgement($private))->toBeTrue()
        ->and(ThreadPublishGuard::requiresAcknowledgement($child->fresh()))->toBeTrue()
        ->and(ThreadPublishGuard::requiresAcknowledgement($shared))->toBeTrue();

    ThreadPublishGuard::assertAcknowledged($team, false);
    ThreadPublishGuard::assertAcknowledged($private, true);

    expect(fn () => ThreadPublishGuard::assertAcknowledged($private, false))->toThrow(function (ValidationException $exception): void {
        expect($exception->status)->toBe(422)
            ->and($exception->errors())->toBe(['acknowledged_private_publish' => [ThreadPublishGuard::MESSAGE]]);
    });
});
