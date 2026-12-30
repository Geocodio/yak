<?php

use App\Enums\NeedsYouReason;
use App\Enums\StepHoldAnswer;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Jobs\Threads\RefreshHoldAnswerersJob;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\ThreadWaits;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    freezeTestClock();
    Queue::fake();
    $this->repository = Repository::factory()->create(['slug' => 'acme/storefront']);
    $this->dana = holdRewritePerson($this, 'Dana Scully', 701);
});

/** A linked person, with their write access cached when `$access` is given. */
function holdRewritePerson(object $test, string $name, int $githubId, ?string $access = null): User
{
    $person = User::factory()->create(['name' => $name, 'github_id' => $githubId]);

    if ($access !== null) {
        holdRewriteAccess($test, $person, $access);
    }

    return $person;
}

function holdRewriteAccess(object $test, User $person, string $access): void
{
    RemoteRead::put(GitHubWriteAccess::readKey($test->repository, $person), $access);
}

function holdRewriteThread(object $test, array $attributes = []): Thread
{
    return Thread::factory()->create(['repo' => $test->repository->slug, 'owner_user_id' => $test->dana->id, ...$attributes]);
}

function holdRewritePrivate(object $test, User ...$sharedWith): Thread
{
    $thread = holdRewriteThread($test, ['visibility' => ThreadVisibility::Private]);

    foreach ($sharedWith as $person) {
        ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $person->id]);
    }

    return $thread;
}

/** A step held now, stored with the rule of this moment. */
function holdRewriteStep(Thread $thread, array $attributes = []): StepHold
{
    return StepHold::factory()->create(['thread_id' => $thread->id, ...HoldAnswerers::forNewHold($thread), ...$attributes]);
}

it('lets only a person who can see the thread and freshly writes to its repository answer a team thread', function () {
    holdRewriteAccess($this, $this->dana, 'write');
    $reader = holdRewritePerson($this, 'Sam Reader', 702, 'read');
    $thread = holdRewriteThread($this);
    holdRewriteStep($thread);

    expect(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($thread, $reader))->toBeFalse();

    // Stale while it is being read again: no answer, but still shown as the person the step waits for.
    $this->travel(11)->minutes();
    RemoteRead::markRefreshing(GitHubWriteAccess::readKey($this->repository, $this->dana));
    expect(HoldAnswerers::canAnswer($thread, $this->dana))->toBeFalse()
        ->and(HoldAnswerers::waitsFor($thread, $this->dana))->toBeTrue()
        ->and(HoldAnswerers::names($thread))->toBe(['Dana']);

    RemoteRead::clearMarkedRefresh(GitHubWriteAccess::readKey($this->repository, $this->dana));
    expect(HoldAnswerers::names($thread))->toBe([]);
});

it('refuses a writer who cannot see the private thread', function () {
    holdRewriteAccess($this, $this->dana, 'write');
    $outsider = holdRewritePerson($this, 'Lee Chen', 703, 'write');
    $thread = holdRewritePrivate($this);
    $hold = holdRewriteStep($thread);

    expect($hold->answerable_by)->toBe('writers')
        ->and(HoldAnswerers::canAnswer($thread, $outsider))->toBeFalse();
});

it('lets the people who can drive a thread without a GitHub repository answer, and nobody else', function (string $repo) {
    Repository::workspace();
    $thread = holdRewriteThread($this, ['repo' => $repo, 'visibility' => ThreadVisibility::Private]);
    $hold = holdRewriteStep($thread);

    expect($hold)->answerable_by->toBe('drivers')->answerer_ids->toBe([$this->dana->id])
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($thread, User::factory()->create()))->toBeFalse()
        ->and(HoldAnswerers::names($thread))->toBe(['Dana']);
})->with(['the workspace' => Repository::WORKSPACE_SLUG, 'a repository Yak does not know' => 'acme/unknown']);

it('hands a private thread to its people only when none of them can write', function (string $case) {
    $sam = User::factory()->create(['name' => 'Sam Rivera', 'github_id' => null]);
    $thread = holdRewritePrivate($this, $sam);
    $case === 'reads only' ? holdRewriteAccess($this, $this->dana, 'read') : $this->dana->forceFill(['github_id' => null])->save();

    $hold = holdRewriteStep($thread);

    expect($hold->answerable_by)->toBe('drivers')
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($thread, $sam))->toBeTrue();
})->with(['reads only', 'unlinked']);

it('keeps the write rule for a team thread and for a private one a writer can see', function (ThreadVisibility $visibility) {
    holdRewriteAccess($this, $this->dana, 'read');
    $thread = $visibility === ThreadVisibility::Team ? holdRewriteThread($this) : holdRewritePrivate($this, holdRewritePerson($this, 'Lee Chen', 703, 'write'));
    $hold = holdRewriteStep($thread);

    expect($hold->answerable_by)->toBe('writers')
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeFalse();
})->with([ThreadVisibility::Team, ThreadVisibility::Private]);

it('keeps who may answer as it was when the step was held, whatever the visibility and shares become', function () {
    holdRewriteAccess($this, $this->dana, 'read');
    $thread = holdRewritePrivate($this);
    $hold = holdRewriteStep($thread);
    $teammate = holdRewritePerson($this, 'Lee Chen', 704, 'write');

    $thread->forceFill(['visibility' => ThreadVisibility::Team])->save();

    expect($hold->answerable_by)->toBe('drivers')
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($thread, $teammate))->toBeFalse();
});

it('takes the answer from a named driver who can no longer see the thread', function () {
    $sam = User::factory()->create(['github_id' => null]);
    holdRewriteAccess($this, $this->dana, 'read');
    $thread = holdRewritePrivate($this, $sam);
    holdRewriteStep($thread);

    ThreadShare::query()->where('user_id', $sam->id)->delete();

    expect(HoldAnswerers::canAnswer($thread, $sam))->toBeFalse();
});

it('takes the strictest rule of the open steps', function (array $rules, bool $danaMay, bool $samMay) {
    $sam = User::factory()->create(['github_id' => null]);
    holdRewriteAccess($this, $this->dana, 'write');
    $thread = holdRewriteThread($this);

    foreach ($rules as [$answerableBy, $who]) {
        StepHold::factory()->create(['thread_id' => $thread->id, 'answerable_by' => $answerableBy, 'answerer_ids' => $who === null ? null : array_map(fn (string $name): int => $name === 'dana' ? $this->dana->id : $sam->id, $who)]);
    }

    expect(HoldAnswerers::canAnswer($thread, $this->dana))->toBe($danaMay)
        ->and(HoldAnswerers::canAnswer($thread, $sam))->toBe($samMay);
})->with([
    'one still pending' => [[['writers', null], ['pending', null]], false, false],
    'writers beside drivers' => [[['drivers', ['sam']], ['writers', null]], true, false],
    'only the drivers every step names' => [[['drivers', ['dana', 'sam']], ['drivers', ['sam']]], false, true],
]);

it('judges an allowance being taken back by the newest step that has a rule', function () {
    holdRewriteAccess($this, $this->dana, 'write');
    $sam = User::factory()->create(['github_id' => null]);
    $thread = holdRewriteThread($this);
    $answered = ['thread_id' => $thread->id, 'answer' => StepHoldAnswer::AllowOnce, 'answered_at' => now()];
    StepHold::factory()->create([...$answered, 'answerable_by' => 'writers']);
    StepHold::factory()->create([...$answered, 'answerable_by' => 'drivers', 'answerer_ids' => [$sam->id]]);
    StepHold::factory()->create([...$answered, 'answerable_by' => 'pending']);

    expect(HoldAnswerers::canAnswer($thread, $sam))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeFalse();

    // A stop of the settings check waits for people now: the step answered before says nothing about them.
    $thread->forceFill(['settings_changed_at' => now()])->save();
    expect(HoldAnswerers::canAnswer($thread, $sam))->toBeFalse()
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue();
});

it('lets nobody answer while access is unknown, then sets the rule from the people who could see the thread when the step was held', function (string $access, string $rule) {
    $thread = holdRewritePrivate($this);
    $hold = holdRewriteStep($thread);

    expect($hold)->answerable_by->toBe('pending')->answerer_ids->toBe([$this->dana->id])
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeFalse()
        ->and(HoldAnswerers::isCheckingAccess($thread))->toBeTrue()
        ->and(HoldAnswerers::isCheckingAccessOf($thread, $this->dana))->toBeTrue();

    HoldAnswerers::settlePending($thread);
    expect($hold->refresh()->answerable_by)->toBe('pending');

    // A writer shared in after the step was held gets no say in it.
    $later = holdRewritePerson($this, 'Lee Chen', 706, 'write');
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $later->id]);
    holdRewriteAccess($this, $this->dana, $access);
    HoldAnswerers::settlePending($thread);

    expect($hold->refresh()->answerable_by)->toBe($rule)
        ->and(HoldAnswerers::isCheckingAccess($thread))->toBeFalse()
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($thread, $later))->toBe($rule === 'writers');
})->with(['reads only' => ['read', 'drivers'], 'writes' => ['write', 'writers']]);

it('says that a writer whose access is not read yet is being checked', function () {
    $thread = holdRewriteThread($this);
    holdRewriteStep($thread);

    expect(HoldAnswerers::isCheckingAccess($thread))->toBeFalse()
        ->and(HoldAnswerers::isCheckingAccessOf($thread, $this->dana))->toBeTrue();

    holdRewriteAccess($this, $this->dana, 'read');
    expect(HoldAnswerers::isCheckingAccessOf($thread, $this->dana))->toBeFalse();
});

it('names the people who may answer with the owner first, and tells each person what the step waits for', function () {
    holdRewriteAccess($this, $this->dana, 'write');
    $sam = holdRewritePerson($this, 'Sam Rivera', 702, 'write');
    $lee = holdRewritePerson($this, 'Lee Chen', 703, 'read');
    $thread = holdRewriteThread($this);

    foreach ([$sam, $lee] as $position => $person) {
        $thread->participants()->create(['user_id' => $person->id, 'position' => $position + 1, 'first_acted_at' => now()]);
    }

    holdRewriteStep($thread);

    expect(HoldAnswerers::names($thread))->toBe(['Dana', 'Sam'])
        ->and(HoldAnswerers::refusal($thread, $this->dana)->getMessage())->toBe('Answer the held step first.')
        ->and(HoldAnswerers::refusal($thread, $lee)->getMessage())->toBe('Waits for Dana and Sam');

    $this->travel(11)->minutes();
    expect(HoldAnswerers::refusal($thread)->getMessage())->toBe('Waits for someone with write access');
});

it('needs you only for a person who may answer the open step', function () {
    holdRewriteAccess($this, $this->dana, 'write');
    $reader = holdRewritePerson($this, 'Sam Reader', 702, 'read');
    $thread = holdRewriteThread($this);
    $hold = holdRewriteStep($thread);
    $wait = fn (User $viewer): ?array => ThreadWaits::for(collect([$thread->fresh()]), $viewer)[$thread->id];

    expect($wait($this->dana))->reason->toBe(NeedsYouReason::HeldStep)->isForViewer->toBeTrue()->label->toBe('Step held · Publish the package')
        ->and($wait($reader)['isForViewer'] ?? false)->toBeFalse();

    $hold->forceFill(['answer' => StepHoldAnswer::AllowOnce, 'answered_at' => now()])->save();
    expect($wait($this->dana))->toBeNull();
});

it('reads who may answer a list of waiting threads with the same number of queries', function () {
    holdRewriteAccess($this, $this->dana, 'write');
    $threads = collect([holdRewriteThread($this), holdRewriteThread($this), holdRewriteThread($this)]);
    $threads->each(fn (Thread $thread) => holdRewriteStep($thread));
    DB::enableQueryLog();
    $queries = function (int $count) use ($threads): int {
        $list = $threads->take($count)->map(fn (Thread $thread): Thread => Thread::query()->findOrFail($thread->id));
        DB::flushQueryLog();
        expect(collect(ThreadWaits::for($list, $this->dana))->where('isForViewer', true))->toHaveCount($count);

        return count(DB::getQueryLog());
    };

    expect($queries(3))->toBe($queries(1));
});

it('asks GitHub in the background for everyone whose access decides the rule', function () {
    $sam = holdRewritePerson($this, 'Sam Rivera', 702);
    $lee = holdRewritePerson($this, 'Lee Chen', 703);
    $kept = holdRewritePerson($this, 'Kim Park', 704, 'write');
    $unlinked = User::factory()->create(['github_id' => null]);
    $thread = holdRewritePrivate($this, $sam, $unlinked);
    $thread->participants()->create(['user_id' => $lee->id, 'position' => 1, 'first_acted_at' => now()]);
    $pending = StepHold::factory()->create(['thread_id' => $thread->id, 'answerable_by' => 'pending', 'answerer_ids' => [$kept->id]]);
    $asked = [];
    $access = $this->mock(GitHubWriteAccess::class);
    $access->shouldReceive('refresh')->andReturnUsing(function (Repository $repository, User $person, int $seconds) use (&$asked) {
        $asked[$person->name] = $seconds;
    });

    expect(collect(HoldAnswerers::peopleToRead($thread))->pluck('name')->sort()->values()->all())->toBe(collect([$this->dana, $sam, $lee, $kept, $unlinked])->pluck('name')->sort()->values()->all());

    (new RefreshHoldAnswerersJob($thread->id))->handle($access);

    expect($asked)->toHaveKeys(['Dana Scully', 'Sam Rivera', 'Lee Chen', 'Kim Park'])
        ->and(array_unique(array_values($asked)))->toBe([RefreshHoldAnswerersJob::REFRESH_AFTER_SECONDS])
        ->and($pending->refresh()->answerable_by)->toBe('writers');
});

it('reads access while a step is open, its answer is on the way or the settings check stopped the thread', function (string $state, bool $reads) {
    $thread = holdRewriteThread($this, $state === 'stopped' ? ['settings_changed_at' => now()] : []);
    $answered = ['thread_id' => $thread->id, 'answer' => StepHoldAnswer::AllowOnce, 'answered_at' => now()];

    match ($state) {
        'open' => StepHold::factory()->create(['thread_id' => $thread->id]),
        'unsent' => StepHold::factory()->create($answered),
        'sent' => StepHold::factory()->create([...$answered, 'reply_sent_at' => now()]),
        'stopped' => null,
    };

    RefreshHoldAnswerersJob::dispatchForOpenHolds();
    $access = $this->mock(GitHubWriteAccess::class);
    $access->shouldReceive('refresh')->times($reads ? 1 : 0);
    (new RefreshHoldAnswerersJob($thread->id))->handle($access);

    Queue::assertPushed(RefreshHoldAnswerersJob::class, $reads ? 1 : 0);
})->with([
    'open' => ['open', true],
    'answer on the way' => ['unsent', true],
    'answer sent' => ['sent', false],
    'stopped' => ['stopped', true],
]);

it('leaves the steps of a closed thread and the access of the workspace alone', function () {
    Repository::workspace();
    StepHold::factory()->create(['thread_id' => holdRewriteThread($this, ['status' => ThreadStatus::Closed])->id]);
    StepHold::factory()->create(['thread_id' => holdRewriteThread($this, ['repo' => Repository::WORKSPACE_SLUG])->id]);

    RefreshHoldAnswerersJob::dispatchForOpenHolds();

    Queue::assertNothingPushed();
});
