<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadKind;
use App\Enums\ThreadShareMode;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\StackRules;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\RepositoryCardPublisher;
use App\Services\Threads\ThreadSharing;
use Illuminate\Validation\ValidationException;

require_once __DIR__ . '/../../Support/LifecycleStackHelpers.php';

function stackLifeViolation(Closure $action): StackRuleViolation
{
    try {
        $action();
    } catch (StackRuleViolation $violation) {
        return $violation;
    }

    throw new RuntimeException('Expected a StackRuleViolation.');
}

it('gives each spawn refusal a code, a sentence for a person and one for Claude', function (Closure $makeParent, string $code, string $message, string $claudeMessage, ?array $details) {
    config(['yak.threads.max_children' => 2]);
    $parent = $makeParent();
    $rules = app(StackRules::class);

    $refusal = $rules->refusalForSpawn($parent, User::factory()->create());

    expect($refusal->errorCode)->toBe($code)
        ->and($refusal->getMessage())->toBe($message)
        ->and($refusal->status)->toBe(409)
        ->and($refusal->details)->toBe($details ?? ['parentId' => $parent->rootThread()->public_id])
        ->and(stackLifeViolation(fn () => $rules->assertMaySpawn($parent))->getMessage())->toBe($claudeMessage);
})->with([
    'a sub-thread' => [
        fn () => Thread::factory()->child()->create(),
        'sub_thread_cannot_spawn',
        'A sub-thread cannot start sub-threads of its own. Add it to the main thread instead.',
        'Sub-threads cannot spawn their own sub-threads.',
        null,
    ],
    'no repository' => [
        fn () => Thread::factory()->create(['repo' => Thread::UNKNOWN_REPOSITORY]),
        'no_repository',
        ThreadActionRefused::NO_REPOSITORY_SENTENCE,
        'This thread has no repository yet, so it cannot spawn sub-threads.',
        [],
    ],
    'a closed thread' => [
        fn () => Thread::factory()->closed()->create(),
        'thread_closed',
        'This thread is closed, so it cannot start sub-threads.',
        'This thread is closed, so it cannot spawn sub-threads.',
        [],
    ],
    'a thread on a computer' => [
        fn () => Thread::factory()->ownedByDevice()->create(),
        'thread_owned_by_device',
        'Your computer is working on this thread. Hand it back to Yak before adding a sub-thread.',
        'Teleport this session to Yak first.',
        [],
    ],
    'a stopped stack' => [
        fn () => Thread::factory()->create(['stack_stopped_at' => now()]),
        'stack_stopped',
        'This stack was stopped, so it cannot start sub-threads.',
        'This stack was stopped, so it cannot spawn sub-threads.',
        [],
    ],
    'a full stack, closed sub-threads counted' => [
        function () {
            $root = Thread::factory()->create();
            Thread::factory()->child($root)->create();
            Thread::factory()->child($root)->closed()->create();

            return $root;
        },
        'stack_full',
        'This thread has started 2 of 2 sub-threads, the most one thread can have.',
        'A thread can have at most 2 sub-threads.',
        ['count' => 2, 'max' => 2],
    ],
]);

it('allows the last free sub-thread of an open thread, also without an owner', function () {
    config(['yak.threads.max_children' => 2]);
    $root = Thread::factory()->create(['owner_user_id' => null]);
    Thread::factory()->child($root)->create();

    app(StackRules::class)->assertMaySpawn($root);

    expect(app(StackRules::class)->refusalForSpawn($root, User::factory()->create()))->toBeNull();
});

it('refuses a person who cannot see the main thread before any other rule', function () {
    $owner = User::factory()->create();
    $root = Thread::factory()->private($owner)->create(['stack_stopped_at' => now()]);
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($root, $owner, ThreadShareMode::People, [$recipient->id]);
    $rules = app(StackRules::class);

    $refusal = $rules->refusalForSpawn($root, User::factory()->create());

    expect($refusal->errorCode)->toBe('forbidden')
        ->and($refusal->getMessage())->toBe('You do not have access to this.')
        ->and($refusal->status)->toBe(403)
        ->and($refusal->details)->toBe([])
        ->and($rules->refusalForSpawn($root, null)->errorCode)->toBe('forbidden')
        ->and($rules->refusalForSpawn($root, $recipient)->errorCode)->toBe('stack_stopped');
});

it('gives a violation without a code a form error, never a refusal', function () {
    expect(fn () => (new StackRuleViolation('x'))->toRefusal())->toThrow(LogicException::class);

    $exception = (new StackRuleViolation('x'))->toValidationException();

    expect($exception)->toBeInstanceOf(ValidationException::class)
        ->and($exception->errors())->toBe(['stack' => ['Yak could not add this sub-thread. Try again.']]);
});

it('keeps the repository of the parent when none or the same one is named', function (string $repo) {
    $parent = stackLifeParent();

    expect(app(StackRules::class)->resolveChildRepo($parent, ThreadKind::Implement, $repo))->toBeNull();
})->with(['blank' => ' ', 'own name in another case' => 'ACME/Widgets']);

it('takes a repository only for implement and research sub-threads, and only as owner/name', function () {
    $parent = stackLifeParent();
    $rules = app(StackRules::class);

    $kind = stackLifeViolation(fn () => $rules->resolveChildRepo($parent, ThreadKind::General, 'example/web'));
    $name = stackLifeViolation(fn () => $rules->resolveChildRepo($parent, ThreadKind::Implement, 'website'));

    expect($kind->getMessage())->toBe('Only implement and research sub-threads take a repo.')
        ->and($kind->personMessage)->toBe('Only an implement or research sub-thread works in a repository of its own.')
        ->and($kind->field)->toBe('repo')
        ->and($kind->errorCode)->toBeNull()
        ->and($name->getMessage())->toBe('website is not a repository. Give it as owner/name.');
});

it('tells about a repository that Yak cannot reach, with a card only for a request of Claude', function (ThreadKind $kind, bool $showsAccessCard) {
    $parent = stackLifeParent();
    $this->mock(RepositoryCardPublisher::class)->shouldReceive('publishDenied')->times($showsAccessCard ? 1 : 0);
    $person = 'Install the Yak GitHub app on example/missing, or ask an admin.';

    $violation = stackLifeViolation(fn () => app(StackRules::class)->resolveChildRepo($parent, $kind, 'example/missing', $showsAccessCard));

    expect($violation->personMessage)->toBe($person)
        ->and($violation->field)->toBe('repo')
        ->and($violation->getMessage())->toBe($showsAccessCard
            ? 'Yak cannot reach example/missing. The Yak GitHub app cannot see example/missing. The thread now shows the person a card to install the GitHub app on it. Yak continues this request by itself once the repository is connected. End your reply briefly, say that you wait for example/missing, and do not tell the person to change GitHub settings.'
            : $person);
})->with([
    'research asked by Claude' => [ThreadKind::Research, true],
    'implement asked by Claude' => [ThreadKind::Implement, true],
    'implement added by a person' => [ThreadKind::Implement, false],
]);

it('refuses a repository that not everyone who asked can open, before any other answer and without a card', function (bool $isHiddenFromViewer) {
    askGitHubWhoOpensRepositories();
    $parent = stackLifeParent();
    $asker = User::factory()->create();
    YakTask::factory()->create(['thread_id' => $parent->id, 'started_by_user_id' => $asker->id]);
    letOpen(Repository::query()->where('slug', 'acme/widgets')->sole(), RepositoryPermission::Write, $asker);
    letOpen(Repository::factory()->create(['slug' => 'acme/website']), RepositoryPermission::Write);
    $this->mock(RepositoryCardPublisher::class)->shouldNotReceive('publishDenied');

    // Somebody who cannot open it does not find it in the list, which is the other way into the rule.
    $isHiddenFromViewer && $this->actingAs($asker);

    $violation = stackLifeViolation(fn () => app(StackRules::class)->resolveChildRepo($parent, ThreadKind::Implement, 'acme/website', true));

    expect($violation->getMessage())->toBe('Not everyone who asked in this thread can open acme/website on GitHub, so Yak cannot bring it in. Say so to the person and do not try another way.')
        ->and($violation->personMessage)->toBe($violation->getMessage());
})->with(['a listed repository' => false, 'a repository the viewer does not see' => true]);

it('keeps the sub-threads of a thread in a public repository in that repository', function (string $repo) {
    stackLifeOpenRepositoryAccess();
    Repository::factory()->public()->create(['slug' => 'acme/widgets']);
    $parent = stackLifeParent();
    Repository::factory()->create(['slug' => 'acme/website']);

    $violation = stackLifeViolation(fn () => app(StackRules::class)->resolveChildRepo($parent, ThreadKind::Implement, $repo));

    expect($violation->getMessage())->toBe(RepositoryMix::SUB_THREADS_STAY);
})->with(['a listed repository' => 'acme/website', 'an unlisted repository' => 'acme/unlisted']);

it('lets a thread without limits send a sub-thread to another repository, a public one too', function () {
    stackLifeOpenRepositoryAccess();
    $parent = stackLifeParent();
    Repository::factory()->public()->create(['slug' => 'acme/website']);

    expect(app(StackRules::class)->resolveChildRepo($parent, ThreadKind::Implement, 'acme/website'))->toBe('acme/website');
});

it('refuses a research sub-thread in a repository of another GitHub account, but not an implement one', function () {
    stackLifeOpenRepositoryAccess();
    $parent = stackLifeParent();
    Repository::factory()->create(['slug' => 'other/website', 'github_installation_id' => 7]);
    $rules = app(StackRules::class);

    $violation = stackLifeViolation(fn () => $rules->resolveChildRepo($parent, ThreadKind::Research, 'other/website'));

    expect($violation->getMessage())->toBe('other/website belongs to another GitHub account. Start a new thread for it.')
        ->and($rules->resolveChildRepo($parent, ThreadKind::Implement, 'other/website'))->toBe('other/website');
});

it('finds a thread of the own stack by name, by parent or by id', function () {
    $root = Thread::factory()->create(['name' => 'root-thread', 'title' => 'Ship the widget']);
    $alpha = Thread::factory()->child($root)->create(['name' => 'alpha']);
    $beta = Thread::factory()->child($root)->create(['name' => 'beta']);
    $rules = app(StackRules::class);

    expect($rules->resolveTarget($alpha, 'beta')->id)->toBe($beta->id)
        ->and($rules->resolveTarget($alpha, ' parent ')->id)->toBe($root->id)
        ->and($rules->resolveTarget($alpha, (string) $beta->id)->id)->toBe($beta->id)
        ->and($rules->resolveTarget($root, 'alpha')->id)->toBe($alpha->id)
        ->and($rules->resolveTarget($alpha, 'root-thread')->id)->toBe($root->id)
        ->and($rules->resolveTarget($alpha, 'Ship the widget')->id)->toBe($root->id)
        ->and($rules->inSameStack($alpha, $beta))->toBeTrue()
        ->and($rules->inSameStack($alpha, $root))->toBeTrue()
        ->and(fn () => $rules->resolveTarget($root, 'parent'))->toThrow(StackRuleViolation::class, 'No thread "parent" in this stack.');

    $rules->assertMaySend($alpha, $root);
});

it('never finds or messages a thread of another stack, a closed one or itself', function () {
    $root = Thread::factory()->create();
    $alpha = Thread::factory()->child($root)->create();
    $closed = Thread::factory()->child($root)->closed()->create();
    $other = Thread::factory()->create(['name' => 'elsewhere', 'title' => 'Other work']);
    $stranger = Thread::factory()->child($other)->create(['name' => 'stranger']);
    $rules = app(StackRules::class);

    foreach (['elsewhere', 'Other work', 'stranger', (string) $other->id, (string) $stranger->id, 'nope'] as $target) {
        expect(fn () => $rules->resolveTarget($alpha, $target))->toThrow(StackRuleViolation::class, 'in this stack');
    }

    expect($rules->inSameStack($alpha, $stranger))->toBeFalse()
        ->and($rules->inSameStack($root, $other))->toBeFalse()
        ->and(fn () => $rules->assertMaySend($alpha, $stranger))->toThrow(StackRuleViolation::class, 'That thread is not in this stack.')
        ->and(fn () => $rules->assertMaySend($alpha, $closed))->toThrow(StackRuleViolation::class, 'That thread is closed.')
        ->and(fn () => $rules->assertMaySend($alpha, $alpha))->toThrow(StackRuleViolation::class, 'A thread cannot message itself.');
});
