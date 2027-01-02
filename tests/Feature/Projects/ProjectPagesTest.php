<?php

use App\Enums\GitHubVisibility;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadListFilter;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\Projects\ProjectPageData;
use App\Jobs\Projects\DeliverProjectFilesJob;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\LinearOauthConnection;
use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\ProjectFile;
use App\Models\ProjectFileUse;
use App\Models\ProjectMove;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadSecret;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Projects\ProjectFiles;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadList;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    Storage::fake('artifacts');
    Mail::fake();
    Queue::fake();
    Http::preventStrayRequests();
    $this->person = User::factory()->create(['name' => 'Robin Smith']);
    $this->teammate = User::factory()->create(['name' => 'Kim Jones']);
    ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id, 'is_default' => true]);
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    $this->secret = Repository::factory()->create(['slug' => 'acme/secret', 'github_visibility' => GitHubVisibility::Private]);
    letOpen($this->secret, RepositoryPermission::Write, $this->teammate);
    $this->project = Project::factory()->create(['name' => 'Checkout redesign']);
    $this->actingAs($this->person);
});

function threadHere(?Project $project, ?User $owner, array $attributes = []): Thread
{
    return Thread::factory()->create(['project_id' => $project?->id, 'created_by_user_id' => $owner?->id, 'owner_user_id' => $owner?->id, ...$attributes]);
}

/** The Undo that the last answer offers. */
function pressUndo(): void
{
    test()->post((string) session('flashUndo'))->assertRedirect();
}

it('shows what waits with its question and answers, and only counts what the person cannot open', function (): void {
    askGitHubWhoOpensRepositories();
    $asking = threadHere($this->project, $this->person, ['title' => 'Pay with a saved card', 'open_questions' => [['id' => 'q1', 'userId' => $this->person->id, 'runId' => null, 'questions' => [['text' => 'Ask for the code again?', 'options' => ['Always', 'Never']]]]]]);
    $hidden = threadHere($this->project, $this->teammate, ['title' => 'Secret work', 'repo' => 'acme/secret']);
    threadHere($this->project, $this->person, ['title' => 'Old step', 'status' => 'closed', 'closed_at' => now()]);
    ProjectFile::factory()->for($this->project)->containing('x')->create(['name' => 'sketch.html']);
    ProjectFile::factory()->for($this->project)->containing('x')->create(['name' => 'secret-plan.md', 'repositories' => ['acme/secret'], 'thread_id' => $hidden->id]);
    ProjectDecision::factory()->for($this->project)->create(['text' => 'The total stays in sight.', 'thread_id' => $hidden->id]);

    $page = $this->get(route('projects.show', $this->project));

    $page->assertOk()->assertDontSee('Secret work')->assertDontSee('secret-plan')->assertInertia(fn (AssertableInertia $inertia) => $inertia
        ->component('Projects/Show')
        ->has('threads', 1)
        ->where('threads.0.id', $asking->public_id)
        ->where('threads.0.ask', ['kind' => 'reply', 'threadId' => $asking->public_id, 'id' => 'q1', 'text' => 'Ask for the code again?', 'options' => ['Always', 'Never']])
        ->where('closedThreadCount', 1)
        ->where('hiddenThreadCount', 1)
        ->has('files', 1)
        ->where('hiddenFileCount', 1)
        ->where('decisions.0.text', 'The total stays in sight.')
        ->where('decisions.0.thread', null)
        ->where('decisions.0.isFromHiddenThread', true)
        ->where('isLinearConnected', false));
});

it('shows the question of the newest task and the one of a sub-thread', function (): void {
    $question = [['id' => 'scope', 'header' => 'Scope', 'question' => 'Which scope?', 'options' => [['label' => 'Small', 'description' => ''], ['label' => 'Large', 'description' => '']], 'multi_select' => false]];
    $clarifying = threadHere($this->project, $this->person, ['created_at' => now()->subHour()]);
    YakTask::factory()->create(['thread_id' => $clarifying->id]);
    YakTask::factory()->withClarificationQuestions($question)->create(['thread_id' => $clarifying->id]);
    $answered = threadHere($this->project, $this->person, ['created_at' => now()->subHours(2)]);
    YakTask::factory()->withClarificationQuestions($question)->create(['thread_id' => $answered->id]);
    YakTask::factory()->create(['thread_id' => $answered->id]);
    $main = threadHere($this->project, $this->person, ['created_at' => now()->subHours(3)]);
    $child = Thread::factory()->child($main)->create(['created_by_user_id' => $this->person->id, 'owner_user_id' => $this->person->id, 'open_questions' => [['id' => 'q2', 'userId' => $this->person->id, 'runId' => null, 'questions' => [['text' => 'Which size?', 'options' => ['Small', 'Large']]]]]]);

    $this->get(route('projects.show', $this->project))->assertInertia(fn (AssertableInertia $inertia) => $inertia
        ->where('threads.0.id', $clarifying->public_id)
        ->where('threads.0.ask', ['kind' => 'question', 'threadId' => $clarifying->public_id, 'id' => 'scope', 'text' => 'Which scope?', 'options' => ['Small', 'Large']])
        ->where('threads.1.id', $answered->public_id)
        ->where('threads.1.ask', null)
        ->where('threads.2.id', $main->public_id)
        ->where('threads.2.ask', ['kind' => 'reply', 'threadId' => $child->public_id, 'id' => 'q2', 'text' => 'Which size?', 'options' => ['Small', 'Large']]));
});

it('reads the page with as many queries for many quiet threads as for one', function (): void {
    $queriesOf = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        ProjectPageData::for($this->project, $this->person);

        return count(DB::getQueryLog());
    };
    YakTask::factory()->create(['thread_id' => threadHere($this->project, $this->person)->id]);
    $queriesOf();
    $forOne = $queriesOf();

    foreach (range(1, 4) as $_) {
        YakTask::factory()->create(['thread_id' => threadHere($this->project, $this->person)->id]);
    }

    expect($queriesOf())->toBe($forOne);
});

it('names a project once and points to the one that has the name', function (): void {
    $this->post(route('projects.store'), ['name' => 'Mobile app'])->assertRedirect(route('projects.show', Project::query()->where('name', 'Mobile app')->sole()));
    $this->post(route('projects.store'), ['name' => 'checkout REDESIGN'])->assertInvalid(['name' => 'exists already', 'existing' => $this->project->public_id]);
    $this->post(route('projects.store'), ['name' => ' '])->assertInvalid(['name' => 'Give the project a name.']);
});

it('makes a thread a project with its files, and Undo takes both back unless another thread saved a version', function (bool $hasOtherVersion): void {
    $thread = threadHere(null, $this->person);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    Storage::disk('artifacts')->put('1/shared/plan.md', 'the plan');
    Artifact::factory()->create(['yak_task_id' => $task->id, 'filename' => 'plan.md', 'role' => Artifact::SHARED_ROLE, 'disk_path' => '1/shared/plan.md']);

    $this->post(route('threads.project.make', $thread), ['name' => 'Passkeys'])->assertSessionHas('success', 'Passkeys is a project now.');

    $project = Project::query()->where('name', 'Passkeys')->sole();
    expect($thread->refresh()->project_id)->toBe($project->id)
        ->and($project->files()->pluck('name')->all())->toBe(['plan.md']);

    if ($hasOtherVersion) {
        $project->files()->sole()->versions()->create(['version' => 2, 'path' => 'projects/second', 'hash' => 'b', 'bytes' => 1, 'thread_id' => threadHere(null, $this->teammate)->id, 'repositories' => []]);
    }

    pressUndo();

    expect($thread->refresh()->project_id)->toBeNull()
        ->and(Project::query()->whereKey($project->id)->exists())->toBe($hasOtherVersion);
})->with(['alone' => [false], 'with a version of another thread' => [true]]);

it('names the files that stay with the thread when it becomes a project', function (): void {
    $thread = threadHere(null, $this->person);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $thread->id]);

    foreach (['plan.md' => 'the plan', 'report.pdf' => '%PDF-1.7', 'pages.zip' => "PK\x03\x04\0"] as $name => $content) {
        Storage::disk('artifacts')->put("1/shared/{$name}", $content);
        Artifact::factory()->create(['yak_task_id' => $task->id, 'filename' => $name, 'role' => Artifact::SHARED_ROLE, 'disk_path' => "1/shared/{$name}"]);
    }

    Exceptions::fake();

    $this->post(route('threads.project.make', $thread), ['name' => 'Passkeys'])
        ->assertSessionHas('success', 'Passkeys is a project now. These files stay in the thread only: report.pdf and pages.zip.');

    expect($thread->refresh()->project->files()->pluck('name')->all())->toBe(['plan.md']);
    // The refusal has the name of the file, and that name can hold the key.
    Exceptions::assertNotReported(ThreadActionRefused::class);
});

it('moves a thread by hand and says when somebody was faster', function (): void {
    $thread = threadHere(null, $this->person);

    $this->put(route('threads.project.update', $thread), ['project' => $this->project->public_id, 'seen' => null])->assertSessionHas('success', 'Now in Checkout redesign.');
    $this->put(route('threads.project.update', $thread), ['project' => null, 'seen' => null])->assertSessionHas('error', 'Somebody moved this thread to "Checkout redesign" a moment ago.');
    expect($thread->refresh()->project_id)->toBe($this->project->id);

    $this->put(route('threads.project.update', $thread), ['project' => null, 'seen' => $this->project->public_id]);
    expect($thread->refresh()->project_id)->toBeNull();

    pressUndo();
    expect($thread->refresh()->project_id)->toBe($this->project->id);
});

it('closes, takes the close back, and opens for a new thread that starts here', function (): void {
    $thread = threadHere($this->project, $this->person);

    $this->post(route('projects.close', $this->project))->assertSessionHas('success', 'Checkout redesign is closed. Its 1 open thread stays open.');
    expect($this->project->refresh()->isClosed())->toBeTrue();
    $revision = $thread->refresh()->page_revision;
    pressUndo();
    expect($this->project->refresh()->isClosed())->toBeFalse()->and($this->project->reopened)->toBeNull()
        ->and($thread->refresh()->page_revision)->toBeGreaterThan($revision);

    $this->post(route('projects.close', $this->project));
    $this->post(route('threads.store'), ['repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Shorten the address step', 'project' => $this->project->public_id, 'visibility' => 'private'])->assertSessionHasNoErrors();

    $started = Thread::query()->withoutGlobalScopes()->latest('id')->first();
    expect($started->project_id)->toBe($this->project->id)
        ->and($started->visibility->value)->toBe('team')
        ->and($this->project->refresh()->isClosed())->toBeFalse();
    $this->get(route('projects.show', $this->project))->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('project.reopened.byName', 'you')->where('project.reopened.thread.id', $started->public_id));

    $this->post(route('projects.open.undo', $this->project))->assertSessionHas('success');
    expect($this->project->refresh()->isClosed())->toBeTrue()
        ->and($started->refresh()->status->value)->toBe('open');
});

it('goes on in the project of the thread it follows, unless the person starts it as private', function (?string $visibility, string $default, bool $isInProject): void {
    $this->person->update(['default_thread_visibility' => $default]);
    $old = threadHere($this->project, $this->person, ['status' => 'closed', 'closed_at' => now()]);

    $this->post(route('threads.store'), ['repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Shorten the address step', 'follows' => $old->public_id, ...$visibility === null ? [] : ['visibility' => $visibility]])->assertSessionHasNoErrors();

    $started = Thread::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
    expect($started->project_id)->toBe($isInProject ? $this->project->id : null)
        ->and($started->visibility->value)->toBe($isInProject ? 'team' : 'private');
})->with(['team' => ['team', 'private', true], 'private' => ['private', 'team', false], 'private by default' => [null, 'private', false]]);

it('starts no thread in a project that goes on from a private one', function (): void {
    $private = threadHere(null, $this->person, ['visibility' => 'private', 'status' => 'closed', 'closed_at' => now()]);

    $this->post(route('threads.store'), ['repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Shorten the address step', 'follows' => $private->public_id, 'project' => $this->project->public_id])->assertSessionHasErrors('project');

    expect(Thread::query()->withoutGlobalScopes()->where('project_id', $this->project->id)->exists())->toBeFalse();
});

it('asks Yak for a roadmap in a thread of the project', function (): void {
    $this->post(route('projects.roadmap', $this->project))->assertSessionHas('success', 'Yak makes the roadmap now. It comes to the files of this project.');

    expect($this->project->threads()->sole()->title)->toBe('Roadmap of Checkout redesign');
});

it('keeps a decision once per message, and only in the project the thread is in now', function (): void {
    $thread = threadHere($this->project, $this->person);
    $keep = fn (Project $project) => $this->post(route('projects.decisions.store', $project), ['text' => 'A saved card is never shown in full.', 'thread' => $thread->public_id, 'source' => 'm:12']);

    $keep($this->project);
    $keep($this->project);

    $decision = $this->project->decisions()->sole();
    expect($decision->thread_id)->toBe($thread->id)->and($decision->user_id)->toBe($this->person->id);
    $keep(Project::factory()->create())->assertSessionHas('error', fn (string $error): bool => str_contains($error, 'not in'));

    $this->delete(route('projects.decisions.destroy', [$this->project, $decision]));
    expect($this->project->decisions()->count())->toBe(0);
    pressUndo();
    expect($this->project->decisions()->count())->toBe(1);
});

it('does not replace instructions that somebody wrote a moment ago', function (): void {
    $this->patch(route('projects.update', $this->project), ['instructions' => 'Leave the invoices alone.', 'changed_at' => null])->assertSessionHas('success');
    $this->patch(route('projects.update', $this->project), ['instructions' => 'Mine', 'changed_at' => null])->assertSessionHas('error');
    expect($this->project->refresh()->instructions)->toBe('Leave the invoices alone.');

    $this->patch(route('projects.update', $this->project), ['instructions' => null, 'changed_at' => $this->project->instructions_changed_at->toIso8601String()])->assertSessionHas('success');
    expect($this->project->refresh()->instructions)->toBeNull();
});

it('takes files, serves them in a sandbox to who may open them, and takes one out with Undo', function (): void {
    askGitHubWhoOpensRepositories();
    $this->post(route('projects.files.store', $this->project), ['files' => [UploadedFile::fake()->createWithContent('sketch.html', '<b>Pay</b>')]])->assertSessionHas('success', 'sketch.html is in the project now.');
    $file = $this->project->files()->sole();

    expect($this->get(route('projects.files.show', [$this->project, $file]))->assertOk()->headers->get('Content-Security-Policy'))->toBe('sandbox allow-scripts');

    $this->delete(route('projects.files.destroy', [$this->project, $file]))->assertSessionHas('success', 'sketch.html is out of the project.');
    expect($this->project->files()->count())->toBe(0);
    pressUndo();
    expect($this->project->files()->count())->toBe(1);

    $file->refresh()->update(['repositories' => ['acme/secret']]);
    $this->get(route('projects.files.show', [$this->project, $file]))->assertNotFound();
    $this->delete(route('projects.files.destroy', [$this->project, $file]))->assertNotFound();
    $this->get(route('projects.files.show', [Project::factory()->create(), $file]))->assertNotFound();
});

it('reloads the threads once for several files, also when the project gets full on the way', function (): void {
    $thread = threadHere($this->project, $this->person);
    ProjectFile::factory()->count(ProjectFiles::MAX_FILES - 2)->for($this->project)->create();
    $revision = $thread->refresh()->page_revision;
    $upload = fn (string ...$names) => $this->post(route('projects.files.store', $this->project), ['files' => array_map(fn (string $name) => UploadedFile::fake()->createWithContent($name, 'x'), $names)]);

    $upload('one.md', 'two.md')->assertSessionHas('success', '2 files are in the project now.');
    expect($thread->refresh()->page_revision)->toBe($revision + 1);

    $this->project->files()->where('name', 'one.md')->sole()->delete();
    $upload('three.md', 'four.md')->assertSessionHas('error');
    expect($thread->refresh()->page_revision)->toBe($revision + 2)->and($this->project->files()->where('name', 'three.md')->exists())->toBeTrue();
});

it('does not open a removed file until somebody puts it back', function (): void {
    askGitHubWhoOpensRepositories();
    $file = ProjectFile::factory()->containing('text')->create(['project_id' => $this->project->id, 'removed_at' => now()]);

    $this->get(route('projects.files.show', [$this->project, $file]))->assertNotFound();
    $this->post(route('projects.files.restore', [$this->project, $file]))->assertRedirect();
    $this->get(route('projects.files.show', [$this->project, $file]))->assertOk();
});

it('moves a thread to a project that is only in Linear, and makes that project', function (): void {
    $connection = LinearOauthConnection::factory()->create();
    RemoteRead::put("linear-projects:{$connection->id}", [['id' => 'lin-7', 'name' => 'Newsletter', 'url' => null, 'statusType' => 'started']]);
    $thread = threadHere(null, $this->person);

    $this->put(route('threads.project.update', $thread), ['linear_project' => 'lin-7', 'seen' => null])->assertSessionHas('success', 'Now in Newsletter.');
    expect($thread->refresh()->project?->linear_project_id)->toBe('lin-7');
    pressUndo();
    expect(Project::query()->where('linear_project_id', 'lin-7')->exists())->toBeFalse();
});

it('lists every project with what the search needs, without a wait for Linear', function (): void {
    LinearOauthConnection::factory()->create();
    $linked = Project::factory()->inLinear('lin-1')->create(['name' => 'Usage billing', 'linear_number' => 'P-ENG-15']);
    $thread = threadHere($linked, $this->teammate);
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'identifier' => 'ENG-214']);
    $this->put(route('projects.pin', $linked))->assertRedirect();

    $this->get(route('projects.index'))->assertInertia(fn (AssertableInertia $inertia) => $inertia
        ->component('Projects/Index')
        ->has('projects', 2)
        ->where('projects.1', fn ($row): bool => $row['name'] === 'Usage billing' && $row['isPinned'] === true && $row['linearNumber'] === 'P-ENG-15' && $row['openThreadCount'] === 1 && [...$row['issueKeys']] === ['ENG-214'])
        ->where('linear.state', 'loading'));
});

it('puts the projects with an open thread of the person and the pinned ones in the sidebar', function (): void {
    $pinned = Project::factory()->create(['name' => 'Archive']);
    Project::factory()->create(['name' => 'Of the team']);
    $closed = Project::factory()->closed()->create(['name' => 'Old checkout']);
    $this->put(route('projects.pin', $pinned));
    $asking = threadHere($this->project, $this->person, ['open_questions' => [['id' => 'q1', 'userId' => $this->person->id, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => []]]]]]);
    threadHere($closed, $this->person);

    $list = ThreadList::for($this->person, withSidebarExtras: true);

    expect(array_map(fn (array $project): array => [$project['name'], $project['waitingCount'], $project['isPinned']], $list['projects']['yours']))->toBe([['Archive', 0, true], ['Checkout redesign', 1, false]])
        ->and($list['projects']['openCount'])->toBe(3);
    $rows = collect([...$list['needsYou'], ...$list['threads']]);
    expect($rows->firstWhere('id', $asking->public_id)['project']['name'])->toBe('Checkout redesign')
        // A thread names its project also when that is closed.
        ->and($rows->firstWhere('project.name', 'Old checkout')['project']['isClosed'])->toBeTrue();
});

it('counts a build for its own project in the sidebar, also when it stands under an idea without one', function (): void {
    $idea = Thread::factory()->idea($this->person)->create();
    threadHere($this->project, $this->person, ['idea_thread_id' => $idea->id]);

    foreach ([ThreadListFilter::Mine, ThreadListFilter::Everyone, ThreadListFilter::Closed] as $tab) {
        $projects = ThreadList::for($this->person, $tab, withSidebarExtras: true)['projects']['yours'];

        expect(array_map(fn (array $project): array => [$project['name'], $project['waitingCount']], $projects))->toBe([['Checkout redesign', 1]]);
    }
});

it('counts failed threads with one title each for their own project in the sidebar', function (): void {
    foreach ([$this->project, Project::factory()->create(['name' => 'Usage billing'])] as $project) {
        YakTask::factory()->failed()->create(['thread_id' => threadHere($project, $this->person, ['title' => 'Nightly import'])->id]);
    }

    $list = ThreadList::for($this->person, withSidebarExtras: true);
    $counts = fn (array $list): array => array_map(fn (array $project): array => [$project['name'], $project['waitingCount']], $list['projects']['yours']);

    expect(array_column([...$list['needsYou'], ...$list['threads']], 'failureCount'))->toBe([2])
        ->and($counts($list))->toBe([['Checkout redesign', 1], ['Usage billing', 1]])
        ->and($counts(ThreadList::for($this->person, ThreadListFilter::Everyone, withSidebarExtras: true)))->toBe($counts($list));
});

it('says on the thread what it uses and gave, and asks for a file again', function (): void {
    $writer = threadHere($this->project, $this->person, ['title' => 'Pictures']);
    $thread = threadHere($this->project, $this->person);
    $used = ProjectFile::factory()->for($this->project)->containing('two')->create(['name' => 'pictures.html', 'thread_id' => $writer->id]);
    $used->versions()->create(['version' => 2, 'path' => 'x', 'hash' => str_repeat('a', 64), 'bytes' => 1, 'thread_id' => $writer->id, 'repositories' => []]);
    $used->update(['current_version' => 2]);
    $given = ProjectFile::factory()->for($this->project)->containing('three')->create(['name' => 'speed.md', 'thread_id' => $thread->id]);
    ProjectFile::factory()->for($this->project)->containing('four')->create();
    ProjectFileUse::query()->create(['project_file_id' => $used->id, 'thread_id' => $thread->id, 'delivered_version' => 1, 'read_version' => 1]);
    ProjectFileUse::query()->create(['project_file_id' => $given->id, 'thread_id' => $thread->id, 'given_version' => 1]);
    ProjectFileUse::query()->create(['project_file_id' => $given->id, 'thread_id' => $writer->id, 'delivered_version' => 1, 'read_version' => 1]);

    $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $inertia) => $inertia
        ->where('project.current.name', 'Checkout redesign')
        ->where('project.canMove', true)
        ->where('project.position.total', 2)
        ->where('project.uses.0.name', 'pictures.html')
        ->where('project.uses.0.fromTitle', 'Pictures')
        ->where('project.uses.0.hasNewVersion', true)
        ->where('project.gave.0.name', 'speed.md')
        ->where('project.gave.0.usedByTitle', 'Pictures')
        ->where('project.otherFileCount', 1));

    $this->post(route('threads.project.files.retry', $thread))->assertRedirect();
    Queue::assertPushed(DeliverProjectFilesJob::class, 1);
});

it('offers the Linear project of the newest ticket, and uses it with the other threads that belong there', function (): void {
    LinearOauthConnection::factory()->create();
    [$thread, $other] = [threadHere(null, $this->person), threadHere(null, $this->teammate)];

    foreach ([$thread, $other] as $index => $holder) {
        ThreadLinearIssue::factory()->create(['thread_id' => $holder->id, 'identifier' => "ENG-{$index}", 'linear_project_id' => 'lin-9', 'linear_project_name' => 'Search', 'is_linear_project_offered' => true]);
    }

    $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('project.offer', ['issueKey' => 'ENG-0', 'name' => 'Search'])->where('project.current', null));
    $this->post(route('threads.project.linear', $thread))->assertSessionHas('success', 'Now in Search. 1 more thread joined.');

    $project = Project::query()->where('linear_project_id', 'lin-9')->sole();
    expect($thread->refresh()->project_id)->toBe($project->id)->and($other->refresh()->project_id)->toBe($project->id);
    pressUndo();
    expect($thread->refresh()->project_id)->toBeNull()->and($other->refresh()->project_id)->toBeNull()->and(Project::query()->whereKey($project->id)->exists())->toBeFalse();
});

it('links to Linear with the threads that the person may move, says which of them were private, and unlinks', function (bool $isUseInYak): void {
    askGitHubWhoOpensRepositories();
    $connection = LinearOauthConnection::factory()->create();
    RemoteRead::put("linear-projects:{$connection->id}", [['id' => 'lin-7', 'name' => 'Newsletter', 'url' => null, 'statusType' => 'started']]);
    $team = threadHere(null, $this->teammate, ['repo' => Repository::WORKSPACE_SLUG]);
    $own = threadHere(null, $this->person, ['repo' => Repository::WORKSPACE_SLUG, 'visibility' => 'private']);
    $private = threadHere(null, $this->teammate, ['repo' => Repository::WORKSPACE_SLUG, 'visibility' => 'private']);
    $hidden = threadHere(null, $this->teammate, ['repo' => 'acme/secret']);

    foreach ([$team, $own, $private, $hidden] as $thread) {
        ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_project_id' => 'lin-7']);
    }

    $response = $isUseInYak ? $this->post(route('projects.linear.use'), ['linear_project' => 'lin-7']) : $this->put(route('projects.linear.link', $this->project), ['linear_project' => 'lin-7']);

    $project = Project::query()->where('linear_project_id', 'lin-7')->sole();
    $response->assertSessionHas('success', ($isUseInYak ? '' : 'Linked to Newsletter in Linear. ') . '2 open threads joined. One of yours was private. Everyone on the team sees it now.');
    expect($project->is($this->project))->toBe(! $isUseInYak)
        ->and($project->threads()->withoutGlobalScopes()->pluck('id')->sort()->values()->all())->toBe([$team->id, $own->id])
        ->and($private->refresh()->visibility->value)->toBe('private')
        ->and($hidden->refresh()->project_id)->toBeNull();

    pressUndo();
    expect($own->refresh()->visibility->value)->toBe('private')->and($project->threads()->withoutGlobalScopes()->exists())->toBeFalse();

    $this->delete(route('projects.linear.unlink', $project))->assertSessionHas('success');
    expect($project->refresh()->linear_project_id)->toBeNull();
})->with(['Use in Yak' => true, 'Link to Linear' => false]);

it('goes to the list of projects when Undo takes away the project whose page is open', function (): void {
    LinearOauthConnection::factory()->create();
    [$thread, $other] = [threadHere(null, $this->person), threadHere(null, $this->teammate)];

    foreach ([$thread, $other] as $holder) {
        ThreadLinearIssue::factory()->create(['thread_id' => $holder->id, 'linear_project_id' => 'lin-9', 'linear_project_name' => 'Search', 'is_linear_project_offered' => true]);
    }

    $this->post(route('threads.project.linear', $thread))->assertSessionHas('flashUndo');
    $page = route('projects.show', $thread->refresh()->project);

    $this->from($page)->post((string) session('flashUndo'))->assertRedirect(route('projects.index'))->assertSessionHas('success', 'The threads are back where they were.');
    $this->get($page)->assertNotFound();
});

it('stays on the project page when Undo of a link leaves the project', function (): void {
    $connection = LinearOauthConnection::factory()->create();
    RemoteRead::put("linear-projects:{$connection->id}", [['id' => 'lin-7', 'name' => 'Newsletter', 'url' => null, 'statusType' => 'started']]);
    ThreadLinearIssue::factory()->create(['thread_id' => threadHere(null, $this->person, ['repo' => Repository::WORKSPACE_SLUG])->id, 'linear_project_id' => 'lin-7']);
    $this->put(route('projects.linear.link', $this->project), ['linear_project' => 'lin-7']);

    $this->from(route('projects.show', $this->project))->post((string) session('flashUndo'))->assertRedirect(route('projects.show', $this->project));
});

it('asks only the owner about their private thread, and nobody else can move it', function (): void {
    $thread = threadHere(null, $this->person, ['visibility' => 'private']);
    $move = ProjectMove::query()->create(['thread_id' => $thread->id, 'to_project_id' => $this->project->id, 'cause' => 'linear', 'state' => 'asking', 'actor_user_id' => $this->teammate->id, 'issue_identifier' => 'ENG-7']);

    $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('project.question', ['id' => $move->public_id, 'projectName' => 'Checkout redesign', 'issueKey' => 'ENG-7', 'byName' => 'Kim']));

    $this->actingAs($this->teammate);
    $this->put(route('threads.project.update', $thread), ['project' => $this->project->public_id])->assertNotFound();
    $this->post(route('projects.moves.answer', $move), ['allow' => true])->assertSessionHas('error');
    expect($thread->refresh()->visibility->value)->toBe('private');

    $this->actingAs($this->person)->post(route('projects.moves.answer', $move), ['allow' => true])->assertSessionHas('success', 'Now in Checkout redesign. Everyone on the team sees the thread.');
    pressUndo();
    expect($thread->refresh()->visibility->value)->toBe('private')->and($thread->project_id)->toBeNull();
});
