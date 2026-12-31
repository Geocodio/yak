<?php

use App\DataTransferObjects\LinearProjectSnapshot;
use App\Enums\ConnectionAccess;
use App\Enums\ProjectMoveCause;
use App\Enums\ProjectMoveState;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Mail\ProjectMoveMail;
use App\Models\Connection;
use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\ProjectFile;
use App\Models\ProjectMove;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Projects\ProjectCreator;
use App\Services\Projects\ProjectFiles;
use App\Services\Projects\ProjectLifecycle;
use App\Services\Projects\ProjectMoves;
use App\Services\Threads\ThreadSharing;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Mail::fake();
    $this->owner = User::factory()->create(['direct_messages_enabled' => false]);
    $this->teammate = User::factory()->create();
    $this->project = Project::factory()->create(['name' => 'Checkout redesign']);
    $this->moves = app(ProjectMoves::class);
});

function threadOf(User $owner, array $attributes = []): Thread
{
    return Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id, ...$attributes]);
}

/** @return list<string> the kinds of the project lines in the conversation */
function projectLines(Thread $thread): array
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->orderBy('id')->get()->map(fn (ThreadEvent $event): string => $event->payload['kind'])->all();
}

it('moves a team thread for any teammate, says so in the conversation, and puts it back with Undo', function (): void {
    $other = Project::factory()->create();
    $thread = threadOf($this->owner, ['project_id' => $other->id]);

    $move = $this->moves->move($thread, $this->project, $this->teammate, $other->id);

    expect($thread->refresh()->project_id)->toBe($this->project->id)
        ->and(projectLines($thread))->toBe(['project.moved']);

    $this->moves->undo($move, $this->owner);

    expect($thread->refresh()->project_id)->toBe($other->id)
        ->and($move->refresh()->state)->toBe(ProjectMoveState::Undone);
});

it('moves the main thread when somebody moves a sub-thread', function (): void {
    $root = threadOf($this->owner);
    $child = Thread::factory()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);

    $this->moves->move($child, $this->project, $this->owner);

    expect($root->refresh()->project_id)->toBe($this->project->id)
        ->and($child->refresh()->project_id)->toBeNull()
        ->and($child->currentProject()?->id)->toBe($this->project->id);
});

it('opens a private thread to the team only when its owner moves it, and Undo makes it private again for the same people', function (): void {
    $thread = threadOf($this->owner, ['visibility' => ThreadVisibility::Private]);
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $this->teammate->id]);

    expect(fn () => $this->moves->move($thread, $this->project, $this->teammate))->toThrow(AuthorizationException::class)
        ->and($thread->refresh()->project_id)->toBeNull()
        ->and($thread->visibility)->toBe(ThreadVisibility::Private);

    $move = $this->moves->move($thread, $this->project, $this->owner);
    expect($thread->refresh()->visibility)->toBe(ThreadVisibility::Team);

    expect(fn () => $this->moves->undo($move, $this->teammate))->toThrow(AuthorizationException::class);
    $this->moves->undo($move, $this->owner);

    expect($thread->refresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and($thread->project_id)->toBeNull()
        ->and($thread->shares()->pluck('user_id')->all())->toBe([$this->teammate->id]);
});

it('takes the files that a private thread gave out again when Undo makes it private', function (): void {
    Storage::fake('artifacts');
    $kept = ProjectFile::factory()->containing('first')->create(['project_id' => $this->project->id]);
    $thread = threadOf($this->owner, ['visibility' => ThreadVisibility::Private]);
    $move = $this->moves->move($thread, $this->project, $this->owner);
    ProjectFile::factory()->containing('secret')->create(['project_id' => $this->project->id, 'thread_id' => $thread->id]);
    $limits = ['repositories' => ['acme/secret'], 'connection_ids' => [Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Chosen])->id]];
    $kept->versions()->create(['version' => 2, 'path' => 'projects/second', 'hash' => 'b', 'bytes' => 1, 'thread_id' => $thread->id, ...$limits]);
    $kept->update(['current_version' => 2, ...$limits]);
    ProjectFile::factory()->containing('given elsewhere')->create(['thread_id' => $thread->id]);

    $this->moves->undo($move, $this->owner);

    // The first version comes back as the third, so a thread that read the second gets another one.
    expect(ProjectFile::query()->pluck('id')->all())->toBe([$kept->id])
        ->and($kept->refresh()->current_version)->toBe(3)
        ->and($kept->repositories)->toBe([])
        ->and($kept->connection_ids)->toBe([])
        ->and(app(ProjectFiles::class)->openableBy($this->teammate, $this->project->files()->get()))->toHaveCount(1)
        ->and($kept->versions()->pluck('version')->all())->toBe([3])
        ->and($kept->versions()->sole()->path)->not->toBe('projects/second');
});

it('does not put a thread back into a project after it turned private', function (): void {
    $thread = threadOf($this->owner, ['project_id' => $this->project->id]);
    $move = $this->moves->move($thread, null, $this->owner);
    $thread->refresh()->update(['visibility' => ThreadVisibility::Private]);
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $this->teammate->id]);

    expect(fn () => $this->moves->undo($move, $this->teammate))->toThrow(ThreadActionRefused::class, 'This thread is private now');
    expect($thread->refresh()->project_id)->toBeNull();
});

it('keeps a thread private when it read a connection that not everybody may use', function (): void {
    $thread = threadOf($this->owner, ['visibility' => ThreadVisibility::Private]);
    $connection = Connection::factory()->create(['is_sensitive' => true, 'access' => ConnectionAccess::Chosen]);
    ThreadConnectionUse::query()->create(['root_thread_id' => $thread->id, 'connection_id' => $connection->id]);

    expect(fn () => $this->moves->move($thread, $this->project, $this->owner))->toThrow(ThreadActionRefused::class);
    expect($thread->refresh()->visibility)->toBe(ThreadVisibility::Private)->and($thread->project_id)->toBeNull();
});

it('takes a thread out of its project when a sensitive connection makes it private', function (): void {
    $thread = threadOf($this->owner, ['project_id' => $this->project->id]);
    $connection = Connection::factory()->create(['is_sensitive' => true, 'access' => ConnectionAccess::Chosen]);
    $connection->users()->attach(User::query()->pluck('id'));

    expect(app(ConnectionSensitivity::class)->guard($thread, $connection, $this->owner))->toBeNull();

    expect($thread->refresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and($thread->project_id)->toBeNull()
        ->and(projectLines($thread))->toBe(['project.left-private']);
});

it('does not let the share dialog hide a thread of a project', function (): void {
    $thread = threadOf($this->owner, ['project_id' => $this->project->id]);

    expect(fn () => app(ThreadSharing::class)->apply($thread, $this->owner, ThreadShareMode::OnlyMe))->toThrow(ValidationException::class);
    expect($thread->refresh()->visibility)->toBe(ThreadVisibility::Team);
});

it('refuses a move or an Undo that comes after somebody else moved the thread', function (): void {
    $thread = threadOf($this->owner);
    $first = $this->moves->move($thread, $this->project, $this->owner, null);
    $other = Project::factory()->create(['name' => 'Help center']);
    $this->moves->move($thread, $other, $this->teammate, $this->project->id);

    expect(fn () => $this->moves->move($thread, null, $this->owner, $this->project->id))->toThrow(ThreadActionRefused::class, 'Somebody moved this thread to "Help center" a moment ago.')
        ->and(fn () => $this->moves->undo($first, $this->owner))->toThrow(ThreadActionRefused::class);
    expect($thread->refresh()->project_id)->toBe($other->id);
});

it('opens a closed project for a thread that joins it, and Undo closes it as it was', function (): void {
    $closed = Project::factory()->closed('linear_completed')->create();
    $thread = threadOf($this->owner);

    $move = $this->moves->move($thread, $closed, $this->owner);
    expect($closed->refresh()->isClosed())->toBeFalse()
        ->and($closed->reopened)->toMatchArray(['userId' => $this->owner->id, 'threadId' => $thread->id, 'cause' => 'thread']);

    $this->moves->undo($move, $this->owner);
    expect($closed->refresh()->close_reason)->toBe('linear_completed')->and($closed->reopened)->toBeNull();
});

it('asks the owner of a private thread before it follows an issue that somebody else moved', function (string $mover, bool $isNewIssue, bool $asks): void {
    $thread = threadOf($this->owner, ['visibility' => ThreadVisibility::Private]);
    $by = ['owner' => $this->owner, 'teammate' => $this->teammate, 'unknown' => null][$mover];

    $move = $this->moves->follow($thread, $this->project, null, $by, 'ENG-214', $isNewIssue);

    expect($move->state)->toBe($asks ? ProjectMoveState::Asking : ProjectMoveState::Done)
        ->and($thread->refresh()->visibility)->toBe($asks ? ThreadVisibility::Private : ThreadVisibility::Team)
        ->and($thread->project_id)->toBe($asks ? null : $this->project->id);
    Mail::assertQueued(ProjectMoveMail::class, 0);
    Mail::assertSent(ProjectMoveMail::class, fn (ProjectMoveMail $mail): bool => $mail->hasTo($this->owner->email) && $mail->isQuestion === $asks && ! str_contains($mail->sentence(), $thread->title));
})->with([
    'the owner moved it' => ['owner', false, false],
    'a teammate moved it' => ['teammate', false, true],
    'nobody knows who moved it' => ['unknown', false, true],
    'the issue was only just added' => ['owner', true, true],
]);

it('moves the private thread when its owner says yes and leaves it when they say no', function (bool $isAllowed): void {
    $thread = threadOf($this->owner, ['visibility' => ThreadVisibility::Private]);
    $linear = new LinearProjectSnapshot('lin-1', 'Search', 'https://linear.app/acme/project/lin-1', 'started');
    $question = $this->moves->follow($thread, null, $linear, $this->teammate, 'ENG-214');
    expect(Project::query()->where('linear_project_id', 'lin-1')->exists())->toBeFalse()
        ->and(fn () => $this->moves->answer($question, $this->teammate, $isAllowed))->toThrow(AuthorizationException::class);

    $this->moves->answer($question, $this->owner, $isAllowed);

    $project = Project::query()->where('linear_project_id', 'lin-1')->first();
    expect($thread->refresh()->project_id)->toBe($project?->id)
        ->and($project !== null)->toBe($isAllowed)
        ->and($thread->visibility)->toBe($isAllowed ? ThreadVisibility::Team : ThreadVisibility::Private)
        ->and(fn () => $this->moves->answer($question, $this->owner, true))->toThrow(ThreadActionRefused::class);
})->with([true, false]);

it('takes a new project away with Undo only while nothing else is in it', function (bool $hasDecision): void {
    $thread = threadOf($this->owner);
    $project = app(ProjectCreator::class)->create('Passkeys', $this->owner);
    $move = $this->moves->move($thread, $project, $this->owner, cause: ProjectMoveCause::Make, hasCreatedProject: true);

    if ($hasDecision) {
        ProjectDecision::factory()->create(['project_id' => $project->id]);
    }

    $this->moves->undo($move, $this->owner);

    expect(Project::query()->whereKey($project->id)->exists())->toBe($hasDecision)->and($thread->refresh()->project_id)->toBeNull();
})->with([true, false]);

it('brings the threads of a link in with one Undo for all, and asks the owner of a private one', function (): void {
    $elsewhere = Project::factory()->create();
    $team = threadOf($this->owner);
    $placed = threadOf($this->owner, ['project_id' => $elsewhere->id]);
    $private = threadOf($this->owner, ['visibility' => ThreadVisibility::Private]);

    foreach ([$team, $placed, $private] as $thread) {
        $this->moves->joinByLink($thread, $this->project, $this->teammate, 'ENG-1', 'batch-1');
    }

    expect($team->refresh()->project_id)->toBe($this->project->id)
        ->and($placed->refresh()->project_id)->toBe($elsewhere->id)
        ->and($private->refresh()->project_id)->toBeNull()
        ->and(ProjectMove::query()->where('thread_id', $private->id)->sole()->state)->toBe(ProjectMoveState::Asking);

    expect($this->moves->undoBatch('batch-1', $this->teammate))->toBe(['undone' => 1, 'skipped' => 0])
        ->and($team->refresh()->project_id)->toBeNull()
        ->and(ProjectMove::query()->where('state', ProjectMoveState::Asking)->exists())->toBeFalse();
});

it('uses the project of the faster caller when two make one for the same Linear project at once', function (): void {
    $faster = null;
    // The other caller saves its project right after this one saw that there is none.
    DB::listen(function (QueryExecuted $query) use (&$faster): void {
        if ($faster === null && str_starts_with($query->sql, 'select') && in_array('lin-7', $query->bindings, true)) {
            $faster = false;
            $faster = Project::factory()->inLinear('lin-7')->create();
        }
    });

    $project = app(ProjectCreator::class)->forLinear(new LinearProjectSnapshot('lin-7', 'Newsletter', null, null), $this->owner);

    expect($project->is($faster))->toBeTrue()
        ->and($project->wasRecentlyCreated)->toBeFalse()
        ->and(Project::query()->where('linear_project_id', 'lin-7')->count())->toBe(1);
});

it('refuses a name that exists, whatever its case, and says so for a closed project', function (): void {
    $creator = app(ProjectCreator::class);
    Project::factory()->closed()->create(['name' => 'Search']);

    expect(fn () => $creator->create(' checkout REDESIGN ', $this->owner))->toThrow(ValidationException::class, '"Checkout redesign" exists already.')
        ->and(fn () => $creator->create('Search', $this->owner))->toThrow(ValidationException::class, 'It is closed, and new work opens it again.')
        ->and(fn () => $creator->rename($this->project, 'search'))->toThrow(ValidationException::class);

    $creator->rename($this->project, 'Checkout Redesign');
    expect($this->project->refresh()->name)->toBe('Checkout Redesign');
});

it('closes and opens with Linear, but never against a person', function (): void {
    $lifecycle = app(ProjectLifecycle::class);
    $project = Project::factory()->inLinear('lin-1')->create(['name' => 'Search', 'linear_name' => 'Search']);
    $is = fn (string $status, string $name = 'Search'): LinearProjectSnapshot => new LinearProjectSnapshot('lin-1', $name, null, $status);
    $thread = threadOf($this->owner, ['project_id' => $project->id]);

    $lifecycle->followLinear($project, $is('canceled', 'Find things'), 'P-7');
    expect($project->refresh())->close_reason->toBe('linear_canceled')->name->toBe('Find things')->linear_number->toBe('P-7')
        ->and($thread->refresh()->isOpen())->toBeTrue();

    $lifecycle->followLinear($project, new LinearProjectSnapshot('lin-1', 'Secret things', 'https://linear.app/secret', 'canceled', isPublic: false));
    expect($project->refresh())->name->toBe('Find things')->linear_name->toBe('Find things')->linear_url->toBe('https://linear.app/acme/project/lin-1');

    $lifecycle->followLinear($project, $is('started', 'Find things'));
    expect($project->refresh()->isClosed())->toBeFalse()->and($project->reopened['cause'])->toBe('linear');

    $lifecycle->followLinear($project, $is('completed'));
    $lifecycle->open($project->refresh(), $this->owner);
    $lifecycle->followLinear($project, $is('completed'));
    expect($project->refresh()->isClosed())->toBeFalse();

    $lifecycle->close($project, $this->owner);
    $lifecycle->followLinear($project, $is('started'));
    expect($project->refresh()->close_reason)->toBe('person')
        ->and(fn () => $lifecycle->close($project, $this->teammate))->toThrow(ThreadActionRefused::class, 'is closed already');
});
