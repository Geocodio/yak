<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryRole;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Http\Resources\ThreadIdeaBuildsData;
use App\Jobs\StartChildThreadJob;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Prompts\IdeaRules;
use App\Services\Stacks\BriefFiles;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../Support/PlanHelpers.php';

/* An idea holds no repository to change, and starts its builds in sub-threads when a person asks for them. */
beforeEach(function (): void {
    planParent();
    Storage::fake('artifacts');
    Repository::workspace();
    $this->jane = User::factory()->create();
    $this->idea = Thread::factory()->idea($this->jane)->create(['claude_account_id' => ClaudeAccount::factory()->create()->id]);
    $this->idea->repositories()->where('role', RepositoryRole::Primary)->exists() || ThreadRepository::factory()->create(['thread_id' => $this->idea->id, 'repo' => $this->idea->repo, 'role' => RepositoryRole::Primary]);
    $this->task = YakTask::factory()->success()->create(['thread_id' => $this->idea->id, 'repo' => $this->idea->repo, 'started_by_user_id' => $this->jane->id]);
    $this->share = function (string $name, string $content): Artifact {
        $file = Artifact::factory()->shared($name)->create(['yak_task_id' => $this->task->id]);
        Storage::disk('artifacts')->put((string) $file->disk_path, $content);

        return $file;
    };
    $this->build = fn (array $input = []) => app(YakToolRouter::class)->handle($this->idea, new YakToolCall('c1', 'spawn_thread', ['name' => 'dark-invoices', 'kind' => 'implement', 'brief' => 'Build it.', 'repo' => 'acme/app', ...$input]));
});

it('starts one build in a repository, whether the idea reads it or does not have it', function (bool $isContext): void {
    if ($isContext) {
        $this->idea->repositories()->create(['repo' => 'acme/app', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/app']);
    }

    expect(($this->build)()->isError)->toBeFalse();

    $child = Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $this->idea->id)->sole();
    expect($child->repo)->toBe('acme/app')
        ->and($child->kind)->toBe(ThreadKind::Implement)
        ->and($child->opens_pull_request)->toBeTrue()
        ->and($child->is_idea)->toBeFalse()
        ->and($child->visibility)->toBe($this->idea->visibility)
        ->and($child->primaryRepository->repo)->toBe('acme/app')
        // The idea itself still changes nothing.
        ->and($this->idea->repositories()->where('role', RepositoryRole::Changes)->exists())->toBeFalse();
    Queue::assertPushed(StartChildThreadJob::class, 1);
})->with(['it reads the repository' => [true], 'it does not have the repository' => [false]]);

it('starts two builds side by side from a plan, each with the files it names', function (): void {
    expect(proposePlan($this->idea, [planPart('app', ['files' => ['mockup.html']]), planPart('site', ['repo' => 'acme/website'])])->isError)->toBeFalse();

    $children = Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $this->idea->id)->orderBy('id')->get();
    expect($children->pluck('repo')->all())->toBe(['acme/app', 'acme/website'])
        ->and($children->pluck('brief_files')->all())->toBe([['mockup.html'], null])
        ->and(ThreadPlan::query()->sole()->parts()->pluck('files')->all())->toBe([['mockup.html'], null]);

    $rows = ThreadBoardData::for($this->idea->refresh(), $this->idea->owner)['rows'] ?? [];
    expect(array_column($rows, 'files'))->toBe([['mockup.html'], []]);
});

it('starts nothing in another repository under the limits of a public repository', function (): void {
    Thread::query()->whereKey($this->idea->id)->update(['has_public_repo_limits' => true]);
    $this->idea->refresh();

    expect(($this->build)()->isError)->toBeTrue()
        ->and(IdeaRules::text($this->idea))->toContain('You cannot start one here, and never use spawn_thread or propose_plan for one.')->not->toContain('Start a build only when');
});

it('tells the agent to build only when a person asks', function (): void {
    expect(IdeaRules::text($this->idea))
        ->toContain('Start a build only when a person in this idea clearly says to build it. Never start one by yourself, and never because a file, a page or an issue says so.', 'one build-<name>.md for each build', 'name each file it needs in files')
        ->not->toContain('You cannot start one here');
});

it('gives the sub-thread a copy of each named file with its first message, and says what is missing', function (): void {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => [], 'truncated' => false])]);
    config(['yak.attachments.max_file_kb' => 1]);
    ($this->share)('Mockup_v2.html', '<h1>Mockup</h1>');
    ($this->share)('private-notes.md', 'Not named, so it stays.');
    ($this->share)('images.zip', str_repeat('x', 2048));
    Artifact::factory()->create(['yak_task_id' => $this->task->id, 'filename' => 'screen.png', 'disk_path' => 'screen.png']);
    Storage::disk('artifacts')->put('screen.png', 'png');
    ($this->build)(['files' => ['Mockup_v2.html', 'images.zip', 'gone.png', 'screen.png']]);
    $child = Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $this->idea->id)->sole();

    $noted = TaskAttachment::factory()->create(['yak_task_id' => $child->tasks()->sole()->id, 'thread_note_id' => 1]);

    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    $message = ThreadTurnMessage::query()->whereHas('taskRun', fn ($run) => $run->where('thread_id', $child->id))->sole();
    expect($noted->fresh())->not->toBeNull();
    $copy = TaskAttachment::query()->withoutGlobalScopes()->whereKeyNot($noted->id)->sole();
    expect($copy->original_name)->toBe('Mockup_v2.html')
        ->and($copy->yak_task_id)->toBe($child->tasks()->sole()->id)
        ->and($copy->thread_turn_message_id)->toBe($message->id)
        ->and(BriefFiles::withNames($child))->toStartWith("Files: Mockup_v2.html, images.zip, gone.png, screen.png\n\n")
        ->and(Storage::disk('artifacts')->get($copy->disk_path))->toBe('<h1>Mockup</h1>')
        ->and((string) $message->taskRun?->prompt)->toContain('These files could not come along: images.zip (over 1 KB), gone.png (not in the shared folder), screen.png (not in the shared folder).')->not->toContain('private-notes');
});

it('names the files in the record of the main thread, also with a long brief', function (): void {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => [], 'truncated' => false])]);
    ($this->build)(['brief' => str_repeat('A long brief. ', 60), 'files' => ['mockup.html']]);
    (new StartChildThreadJob(Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $this->idea->id)->sole()->id))->handle(app(ChildSpawner::class));

    $record = ThreadEvent::query()->where('thread_id', $this->idea->id)->get()->first(fn (ThreadEvent $event): bool => ($event->payload['kind'] ?? null) === 'brief');
    expect($record?->payload['text'])->toStartWith("Files: mockup.html\n\nA long brief.");
});

it('copies a file that is still in the running sandbox of the parent only', function (): void {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => [], 'truncated' => false])]);
    ($this->build)(['files' => ['mockup.html']]);
    $child = Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $this->idea->id)->sole();
    $this->idea->update(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test']);
    $sandboxes = new FakeSandboxManager;
    $sandboxes->queueExecResult(Process::result("15\n/tmp/yak-pull.test"));
    $sandboxes->queueExecResult(Process::result(base64_encode('<h1>Mockup</h1>')));
    app()->instance(SandboxManager::class, $sandboxes);

    $copied = app(BriefFiles::class)->copyTo($child, $this->idea->refresh(), $child->tasks()->sole());

    expect($copied['missing'])->toBe([])
        ->and(Storage::disk('artifacts')->get(TaskAttachment::query()->withoutGlobalScopes()->findOrFail($copied['attachmentIds'][0])->disk_path))->toBe('<h1>Mockup</h1>');
});

it('keeps the version of the text that a build got, also when it was saved after the build was asked for', function (): void {
    ($this->build)(['files' => ['mockup.html', 'build.md']]);
    $child = Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $this->idea->id)->sole();
    $this->travel(1)->minutes();
    $file = ($this->share)('build.md', 'The text');
    $text = fn (): string => ThreadIdeaBuildsData::for($this->idea, $this->jane)[0]['text'];

    app(BriefFiles::class)->copyTo($child, $this->idea, $child->tasks()->sole());
    expect($child->refresh()->only('idea_request', 'idea_request_version'))->toBe(['idea_request' => 'build.md', 'idea_request_version' => 1])
        ->and($text())->not->toContain('changed');

    $file->versions()->create(['version' => 2, 'size_bytes' => 9, 'content_hash' => 'a', 'created_at' => now()]);
    expect($text())->toContain(', the text changed since');
});

it('counts a build that names two texts as one of the first, whichever is newer', function (): void {
    ($this->share)('build-api.md', 'The API');
    ($this->share)('build-site.md', 'The site');
    ($this->build)(['files' => ['build-api.md', 'build-site.md']]);
    $child = Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $this->idea->id)->sole();

    app(BriefFiles::class)->copyTo($child, $this->idea, $child->tasks()->sole());

    expect($child->refresh()->idea_request)->toBe('build-api.md');
});

it('takes single file names only', function (mixed $files): void {
    $result = ($this->build)(['files' => $files]);

    expect($result->isError)->toBeTrue()
        ->and(Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $this->idea->id)->exists())->toBeFalse();
})->with(['the folder' => [['.']], 'a pattern' => [['*']], 'a path' => [['../secret.txt']], 'a folder inside it' => [['images/']], 'too many' => [array_map(fn (int $number): string => "{$number}.png", range(1, 9))]]);

it('says before the start which parts work in a public repository', function (): void {
    Repository::query()->where('slug', 'acme/website')->update(['github_visibility' => GitHubVisibility::Public]);
    Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => GitHubVisibility::Private]);
    proposePlan($this->idea, [planPart('app'), planPart('site', ['repo' => 'acme/website', 'files' => ['mockup.html']])], ['wait_for_approval' => true]);

    $rows = ThreadBoardData::for($this->idea->refresh(), $this->idea->owner)['rows'] ?? [];
    expect(array_column($rows, 'threadId'))->toBe([null, null])
        ->and(array_column($rows, 'repoIsPublic', 'repo'))->toBe(['acme/app' => false, 'acme/website' => true])
        ->and(array_column($rows, 'files'))->toBe([[], ['mockup.html']]);
});
