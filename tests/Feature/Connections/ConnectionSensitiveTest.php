<?php

use App\Enums\ConnectionAccess;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Enums\ToolSource;
use App\Exceptions\ThreadActionRefused;
use App\Facades\Prompts;
use App\Http\Resources\Redesign\ThreadConnectionRequestsData;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Connection;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadConnectionUse;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadSharing;
use App\YakPromptBuilder;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function () {
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->sam = User::factory()->create(['name' => 'Sam Lee']);
    $this->thread = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => null]);
});

function sensitiveConnection(array $chosen = []): Connection
{
    $connection = Connection::factory()->sensitive()->create(['access' => $chosen === [] ? ConnectionAccess::Everyone : ConnectionAccess::Chosen]);
    $connection->users()->attach(array_map(fn (User $user) => $user->id, $chosen));

    return $connection;
}

it('the first use makes the family private', function () {
    $connection = sensitiveConnection();

    $sentence = app(ConnectionSensitivity::class)->guard($this->thread, $connection, $this->priya);

    expect($sentence)->toBeNull()
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and($this->thread->fresh()->owner_user_id)->toBe($this->priya->id)
        ->and(ThreadConnectionUse::query()->where('root_thread_id', $this->thread->id)->where('connection_id', $connection->id)->exists())->toBeTrue();
});

it('the people who took part keep the thread when they may use the connection', function (bool $isChosen) {
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->thread->update(['owner_user_id' => $jane->id]);
    $child = Thread::factory()->child($this->thread)->create();
    app(ThreadParticipants::class)->record($child, $this->sam);
    $bystander = User::factory()->create();
    $connection = sensitiveConnection($isChosen ? User::query()->get()->all() : []);
    $opens = fn (User $person): int => $this->actingAs($person)->get(route('threads.show', $this->thread))->status();
    expect($opens($this->priya))->toBe(200);

    expect(app(ConnectionSensitivity::class)->guard($this->thread, $connection, $this->priya))->toBeNull();

    expect($this->thread->refresh()->visibility)->toBe(ThreadVisibility::Private)->and($this->thread->owner_user_id)->toBe($jane->id)
        ->and($opens($this->priya))->toBe(200)->and($opens($this->sam))->toBe(200)->and($opens($jane))->toBe(200)
        // Somebody who never took part keeps it only when the connection was chosen for them.
        ->and($opens($bystander))->toBe($isChosen ? 200 : 403);
})->with(['for everyone' => [false], 'for chosen people' => [true]]);

it('a connection that is not sensitive changes nothing', function () {
    $connection = Connection::factory()->create();

    expect(app(ConnectionSensitivity::class)->guard($this->thread, $connection, $this->priya))->toBeNull()
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Team);
});

it('with other people in the thread Yak asks first', function () {
    $connection = sensitiveConnection([$this->priya]);

    [$firstRun, $secondRun] = TaskRun::factory()->count(2)->create(['thread_id' => $this->thread->id])->all();
    $sentence = app(ConnectionSensitivity::class)->guard($this->thread, $connection, $this->priya, $firstRun->id);
    app(ConnectionSensitivity::class)->guard($this->thread, $connection, $this->priya, $secondRun->id);

    expect($sentence)->toContain('sensitive')
        ->and(ThreadConnectionRequest::query()->sole()->task_run_id)->toBe($secondRun->id)
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Team)
        ->and(ThreadConnectionRequest::query()->where('thread_id', $this->thread->id)->where('kind', 'sensitive')->where('state', 'open')->count())->toBe(1);

    $request = ThreadConnectionRequest::query()->firstOrFail();
    app(ConnectionSensitivity::class)->decide($request, $this->priya, true);
    app(ConnectionSensitivity::class)->decide($request->fresh(), $this->sam, false);

    expect($request->fresh()->state)->toBe('allowed')
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and(app(ConnectionSensitivity::class)->guard($this->thread->fresh(), $connection, $this->priya))->toBeNull();
});

it('Do not read keeps the thread as it is and refuses the call', function () {
    $connection = sensitiveConnection([$this->priya]);
    app(ConnectionSensitivity::class)->guard($this->thread, $connection, $this->priya);

    app(ConnectionSensitivity::class)->decide(ThreadConnectionRequest::query()->firstOrFail(), $this->priya, false);

    expect(app(ConnectionSensitivity::class)->guard($this->thread->fresh(), $connection, $this->priya))->toContain('not read')
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Team)
        ->and(ThreadConnectionRequest::query()->count())->toBe(1);
});

it('such a thread can only be shared with people who may use it', function () {
    $connection = sensitiveConnection([$this->priya, $this->sam]);
    app(ConnectionSensitivity::class)->guard($this->thread, $connection, $this->priya);
    $outsider = User::factory()->create();
    $sharing = app(ThreadSharing::class);

    expect(fn () => $sharing->apply($this->thread, $this->priya, ThreadShareMode::People, [$outsider->id]))->toThrow(ThreadActionRefused::class)
        ->and(fn () => $sharing->apply($this->thread, $this->priya, ThreadShareMode::Everyone))->toThrow(ThreadActionRefused::class)
        ->and(fn () => $sharing->addPerson($this->thread, $this->priya, $outsider))->toThrow(ThreadActionRefused::class);

    $sharing->addPerson($this->thread, $this->priya, $this->sam);
    $sharing->apply($this->thread, $this->priya, ThreadShareMode::People, [$this->sam->id]);

    expect($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private);
});

it('a sub-thread reads under the rule of its root', function () {
    $connection = sensitiveConnection();
    $child = Thread::factory()->child($this->thread)->create();

    app(ConnectionSensitivity::class)->guard($child, $connection, $this->priya);

    expect($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and(ThreadConnectionUse::query()->where('root_thread_id', $this->thread->id)->count())->toBe(1);
});

it('follow-up and moved threads keep the rule', function () {
    $connection = sensitiveConnection();
    $use = ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => $connection->id]);
    $next = Thread::factory()->create();

    app(ConnectionSensitivity::class)->copyUses($this->thread, $next);
    app(ConnectionSensitivity::class)->copyUses($this->thread, $next);

    expect(ThreadConnectionUse::query()->where('root_thread_id', $next->id)->where('connection_id', $use->connection_id)->count())->toBe(1);
});

it('fails closed when nobody owns the thread and nobody asks', function () {
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => null, 'created_by_user_id' => null]);
    $connection = sensitiveConnection();

    $sentence = app(ConnectionSensitivity::class)->guard($thread, $connection, null);

    expect($sentence)->toContain('private')
        ->and($thread->fresh()->visibility)->toBe(ThreadVisibility::Team)
        ->and(ThreadConnectionUse::query()->count())->toBe(0);
});

it('lets only a person who may use the connection allow, and nobody else becomes the owner', function () {
    $connection = sensitiveConnection([$this->priya]);
    app(ConnectionSensitivity::class)->guard($this->thread, $connection, $this->priya);
    $request = ThreadConnectionRequest::query()->firstOrFail();

    expect(fn () => app(ConnectionSensitivity::class)->decide($request, $this->sam, true))->toThrow(AuthorizationException::class);

    expect($request->fresh()->state)->toBe('open')
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Team)
        ->and($this->thread->fresh()->owner_user_id)->toBeNull();
});

it('lets only a person who can share the thread allow', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    app(ThreadSharing::class)->addPerson($thread, $owner, $this->priya);
    $connection = sensitiveConnection([$this->priya, $owner]);
    $request = ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => $connection->id, 'user_id' => $this->priya->id, 'kind' => 'sensitive', 'state' => 'open']);

    expect(fn () => app(ConnectionSensitivity::class)->decide($request, $this->priya, true))->toThrow(AuthorizationException::class)
        ->and($thread->fresh()->owner_user_id)->toBe($owner->id);
});

it('lets only a person who can see the thread decline', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    $connection = sensitiveConnection([$this->priya, $owner]);
    $request = ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => $connection->id, 'user_id' => $owner->id, 'kind' => 'sensitive', 'state' => 'open']);

    expect(fn () => app(ConnectionSensitivity::class)->decide($request, $this->priya, false))->toThrow(AuthorizationException::class)
        ->and($request->fresh()->state)->toBe('open');
});

it('the rule is in the prompt of a thread that used a sensitive connection', function () {
    require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
    [$thread, $task] = threadWithTask();
    $connection = sensitiveConnection();

    expect(YakPromptBuilder::threadSystemPrompt($task, $thread))->not->toContain('SENSITIVE DATA:');

    app(ConnectionSensitivity::class)->guard($thread, $connection, $this->priya);

    expect(YakPromptBuilder::threadSystemPrompt($task, $thread->fresh()))->toContain('SENSITIVE DATA:')->toContain('pull request title')->toContain('commit message');
});

it('a removed connection does not open what it closed', function () {
    $connection = sensitiveConnection([$this->priya]);
    $child = Thread::factory()->child($this->thread)->create();
    app(ConnectionSensitivity::class)->guard($this->thread, $connection, $this->priya);
    app(ConnectionSensitivity::class)->decide(ThreadConnectionRequest::query()->sole(), $this->priya, true);
    $sensitivity = app(ConnectionSensitivity::class);
    $prompt = fn (): string => YakPromptBuilder::threadSystemPrompt(YakTask::factory()->create(['thread_id' => $this->thread->id]), $this->thread->fresh());
    $rule = trim(Prompts::render('partials-sensitive-connections'));
    expect($prompt())->toContain($rule);

    $this->actingAs(User::factory()->admin()->create())->delete(route('connections.destroy', $connection))->assertRedirect();

    $openTeamThread = Thread::factory()->create(['visibility' => ThreadVisibility::Team]);
    expect(ThreadConnectionUse::query()->where('root_thread_id', $this->thread->id)->exists())->toBeTrue()
        ->and($sensitivity->mayOpenFilesOf($child, $this->sam))->toBeFalse()
        ->and($sensitivity->mayOpenFilesOf($child, null))->toBeFalse()
        ->and($sensitivity->mayOpenFilesOf($child, $this->priya))->toBeTrue()
        ->and(fn () => app(ThreadSharing::class)->addPerson($this->thread->fresh(), $this->priya, $this->sam))->toThrow(ThreadActionRefused::class)
        ->and($sensitivity->mayCarryInto($openTeamThread, $this->thread))->toBeFalse()
        ->and($prompt())->toContain($rule);
});

it('asks before text of a thread that read a removed connection goes into an open thread', function () {
    $connection = sensitiveConnection([$this->priya]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => $connection->id]);
    $this->actingAs(User::factory()->admin()->create())->delete(route('connections.destroy', $connection))->assertRedirect();
    $current = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $this->priya->id]);

    expect(app(ConnectionSensitivity::class)->carryInto($current, $this->thread, $this->priya, null))->toBeFalse();

    $card = ThreadConnectionRequestsData::for($current->fresh(), $this->priya)[0];
    expect($card['connection'])->toBe($connection->name)->and($card['canAllow'])->toBeTrue();
    $this->actingAs($this->priya)->post(route('threads.connection-requests.decide', [$current, $card['id']]), ['allow' => true])->assertRedirect();
    expect($current->fresh()->visibility)->toBe(ThreadVisibility::Private);
});

it('a turn of another thread never becomes the turn on a card', function (string $from) {
    $connection = sensitiveConnection([$this->priya]);
    $target = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $this->priya->id]);
    $own = TaskRun::factory()->create(['thread_id' => $target->id]);
    $other = $from === 'sub-thread' ? Thread::factory()->child($target)->create() : $this->thread;
    $foreign = TaskRun::factory()->create(['thread_id' => $other->id]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => $connection->id]);
    $ask = function () use ($from, $connection, $target, $other, $foreign): void {
        if ($from === 'sub-thread') {
            app(ConnectionSensitivity::class)->guard($other, $connection, $this->priya, $foreign->id);
        } else {
            expect(fn () => ThreadTarget::carryFromCaller(new ToolCaller($this->priya, $this->thread, ToolSource::Thread), $target))->toThrow(ToolRefused::class);
        }
    };
    $card = fn () => ThreadConnectionRequest::query()->where('thread_id', $target->id)->sole();

    $ask();
    expect($card()->task_run_id)->toBeNull();

    // The thread's own turn stays on an open card when another thread asks again.
    app(ConnectionSensitivity::class)->guard($target, $connection, $this->priya, $own->id);
    $ask();
    expect($card()->task_run_id)->toBe($own->id);
})->with(['moved text', 'sub-thread']);

it('turning a sensitive connection off does not close the files for the people it is for', function () {
    $connection = sensitiveConnection([$this->priya]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => $connection->id]);
    $connection->update(['is_active' => false]);

    expect(app(ConnectionSensitivity::class)->mayOpenFilesOf($this->thread, $this->priya))->toBeTrue()
        ->and(app(ConnectionSensitivity::class)->mayOpenFilesOf($this->thread, $this->sam))->toBeFalse();
});
