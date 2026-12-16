<?php

use App\Enums\ThreadKind;
use App\Enums\ThreadShareMode;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Models\Thread;
use App\Models\User;
use App\Services\Stacks\StackRules;
use App\Services\Threads\ThreadSharing;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->rules = new StackRules;
    config(['yak.threads.max_children' => 12]);
});

dataset('spawn refusals', [
    'a child' => [
        fn () => Thread::factory()->child(Thread::factory()->private()->create())->create(),
        'sub_thread_cannot_spawn',
        'A sub-thread cannot start sub-threads of its own. Add it to the main thread instead.',
        'Sub-threads cannot spawn their own sub-threads.',
    ],
    'a closed root' => [
        fn () => Thread::factory()->private()->closed()->create(),
        'thread_closed',
        'This thread is closed, so it cannot start sub-threads.',
        'This thread is closed, so it cannot spawn sub-threads.',
    ],
    'a device-owned root' => [
        fn () => Thread::factory()->private()->ownedByDevice()->create(),
        'thread_owned_by_device',
        'Your computer is working on this thread. Hand it back to Yak before adding a sub-thread.',
        'Teleport this session to Yak first.',
    ],
    'a stopped stack' => [
        fn () => Thread::factory()->private()->create(['stack_stopped_at' => now()]),
        'stack_stopped',
        'This stack was stopped, so it cannot start sub-threads.',
        'This stack was stopped, so it cannot spawn sub-threads.',
    ],
    'a full stack' => [
        function () {
            $root = Thread::factory()->private()->create();
            Thread::factory()->child($root)->count(12)->create();

            return $root;
        },
        'stack_full',
        'This thread has started 12 of 12 sub-threads, the most one thread can have.',
        'A thread can have at most 12 sub-threads.',
    ],
]);

it('gives each spawn refusal a code and a sentence for a person', function (Closure $makeParent, string $code, string $message, string $claudeMessage) {
    $parent = $makeParent();
    $refusal = $this->rules->refusalForSpawn($parent, $parent->rootThread()->owner);

    expect($refusal)->toBeInstanceOf(ThreadActionRefused::class)
        ->and($refusal->errorCode)->toBe($code)
        ->and($refusal->getMessage())->toBe($message)
        ->and($refusal->status)->toBe(409);

    if ($code === 'sub_thread_cannot_spawn') {
        expect($refusal->details)->toBe(['parentId' => $parent->rootThread()->public_id]);
    } elseif ($code === 'stack_full') {
        expect($refusal->details)->toBe(['count' => 12, 'max' => 12]);
    } else {
        expect($refusal->details)->toBe([]);
    }

    expect(fn () => $this->rules->assertMaySpawn($parent))->toThrow(StackRuleViolation::class, $claudeMessage);
})->with('spawn refusals');

it('refuses a person who cannot see the thread before any other rule, and lets a share recipient reach the other rules', function () {
    $owner = User::factory()->create();
    $root = Thread::factory()->private($owner)->create(['stack_stopped_at' => now()]);
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($root, $owner, ThreadShareMode::People, [$recipient->id]);

    $refusal = $this->rules->refusalForSpawn($root, User::factory()->create());

    expect($refusal->errorCode)->toBe('forbidden')
        ->and($refusal->getMessage())->toBe('You do not have access to this.')
        ->and($refusal->status)->toBe(403)
        ->and($refusal->details)->toBe([])
        ->and($this->rules->refusalForSpawn($root, null)->errorCode)->toBe('forbidden')
        ->and($this->rules->refusalForSpawn($root, $recipient)->errorCode)->toBe('stack_stopped');
});

it('allows an open root with room', function () {
    $owner = User::factory()->create();
    $root = Thread::factory()->private($owner)->create();

    expect($this->rules->refusalForSpawn($root, $owner))->toBeNull();
});

it('counts every child toward the cap', function () {
    $root = Thread::factory()->private()->create();
    Thread::factory()->child($root)->count(11)->create();
    Thread::factory()->child($root)->closed()->create();

    $refusal = $this->rules->refusalForSpawn($root, $root->owner);

    expect($refusal->errorCode)->toBe('stack_full')
        ->and($refusal->details)->toBe(['count' => 12, 'max' => 12]);
});

it('converts a violation without a code only by mistake', function () {
    expect(fn () => (new StackRuleViolation('x'))->toRefusal())->toThrow(LogicException::class);

    $exception = (new StackRuleViolation('x'))->toValidationException();

    expect($exception)->toBeInstanceOf(ValidationException::class)
        ->and($exception->errors())->toBe(['stack' => ['Yak could not add this sub-thread. Try again.']]);
});

it('gives each repository refusal a field and a sentence for a person', function (ThreadKind $kind, string $repo, string $claudeMessage, string $personMessage) {
    $parent = Thread::factory()->create();

    try {
        $this->rules->resolveChildRepo($parent, $kind, $repo, showsAccessCard: true);
        $this->fail('Expected a StackRuleViolation.');
    } catch (StackRuleViolation $violation) {
        expect($violation->field)->toBe('repo')
            ->and($violation->errorCode)->toBeNull()
            ->and($violation->getMessage())->toBe($claudeMessage)
            ->and($violation->personMessage)->toBe($personMessage);
    }
})->with([
    'general' => [ThreadKind::General, 'example/web', 'Only implement and research sub-threads take a repo.', 'Only an implement or research sub-thread works in a repository of its own.'],
    'unknown repository for research' => [ThreadKind::Research, 'example/missing', 'Yak cannot reach example/missing. The Yak GitHub app cannot see example/missing. The thread now shows the person a card to install the GitHub app on it. Yak continues this request by itself once the repository is connected. End your reply briefly, say that you wait for example/missing, and do not tell the person to change GitHub settings.', 'Install the Yak GitHub app on example/missing, or ask an admin.'],
    'unknown repository' => [ThreadKind::Implement, 'example/missing', 'Yak cannot reach example/missing. The Yak GitHub app cannot see example/missing. The thread now shows the person a card to install the GitHub app on it. Yak continues this request by itself once the repository is connected. End your reply briefly, say that you wait for example/missing, and do not tell the person to change GitHub settings.', 'Install the Yak GitHub app on example/missing, or ask an admin.'],
]);
