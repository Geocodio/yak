<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadKind;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\LinkOlderIdeaBuilds;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/* An idea knows the threads that build it, so it links them and does not offer their text again. */
beforeEach(function (): void {
    Queue::fake();
    Storage::fake('artifacts');
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->jane = User::factory()->create();
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->jane->id, 'validated_at' => now()]);
    $this->idea = Thread::factory()->idea($this->jane)->create(['created_at' => now()->subDay()]);
    $this->task = YakTask::factory()->success()->create(['thread_id' => $this->idea->id, 'repo' => $this->idea->repo]);
    $this->share = function (string $name, string $content = 'The text'): Artifact {
        $file = Artifact::factory()->shared($name)->create(['yak_task_id' => $this->task->id, 'kept_from_version' => 1, 'created_at' => now()->subHour()]);
        Storage::disk('artifacts')->put((string) $file->disk_path, $content);

        return $file;
    };
    $this->start = fn (array $input = []) => $this->actingAs($this->jane)->post(route('threads.store'), ['mode' => 'fix', 'repo' => 'acme/app', 'description' => 'Build the text', 'visibility' => 'private', 'idea' => $this->idea->public_id, 'idea_request' => 'build.md', 'idea_request_version' => 1, ...$input]);
    $this->builds = fn (?User $viewer = null): array => $this->actingAs($viewer ?? $this->jane)->get(route('threads.show', $this->idea))->viewData('page')['props']['idea']['builds'];
    $this->build = fn (array $attributes = []): Thread => Thread::factory()->private($this->jane)->create(['repo' => 'acme/app', 'title' => 'Dark invoices', 'idea_thread_id' => $this->idea->id, 'idea_request' => 'build.md', ...$attributes]);
});

it('links a build that starts from the form', function (): void {
    ($this->share)('build.md');
    ($this->start)()->assertSessionHasNoErrors();

    $thread = Thread::query()->withoutGlobalScopes()->whereKeyNot($this->idea->id)->sole();
    expect(($this->builds)())->toBe([['key' => (string) $thread->id, 'id' => $thread->public_id, 'title' => $thread->title, 'text' => 'Working', 'tone' => 'info', 'request' => 'build.md', 'isOver' => false]]);
});

it('starts the thread without a link when it builds no idea that the person sees', function (Closure $input): void {
    ($this->start)($input->call($this))->assertSessionHasNoErrors();

    expect(Thread::query()->withoutGlobalScopes()->where('repo', 'acme/app')->sole()->idea_thread_id)->toBeNull();
})->with([
    'research' => [fn (): array => ['mode' => 'research']],
    'the idea of somebody else' => [fn (): array => ['idea' => Thread::factory()->idea()->create()->public_id]],
    'a thread that is no idea' => [fn (): array => ['idea' => Thread::factory()->create(['repo' => 'acme/other'])->public_id]],
    'a sub-thread of an idea' => [fn (): array => ['idea' => Thread::factory()->child($this->idea)->create(['is_idea' => true, 'repo' => 'acme/other'])->public_id]],
]);

it('refuses a request that is no build file', function (): void {
    ($this->start)(['idea_request' => '../secret.md'])->assertSessionHasErrors('idea_request');
});

it('says how a build stands, and lets a text go again only after a close without a merge', function (array $thread, array $pullRequest, string $text, string $tone, bool $isOver): void {
    $build = ($this->build)($thread);
    YakTask::factory()->success()->create(['thread_id' => $build->id]);
    $pullRequest === [] || ThreadRepository::query()->updateOrCreate(['thread_id' => $build->id, 'repo' => 'acme/app'], ['role' => 'primary', 'sandbox_path' => '/workspace', 'pull_request_number' => 412, 'pull_request_url' => 'https://github.com/acme/app/pull/412', ...$pullRequest]);

    expect(($this->builds)()[0])->toMatchArray(['text' => $text, 'tone' => $tone, 'isOver' => $isOver]);
})->with([
    'open pull request' => [[], ['pull_request_state' => 'open'], '#412, open', 'ok', false],
    'merged and closed' => [['status' => 'closed'], ['pull_request_state' => 'merged'], 'Merged', 'ok', false],
    'closed without a merge' => [['status' => 'closed'], ['pull_request_state' => 'closed'], 'Closed without a merge', 'neutral', true],
    'open thread whose pull request closed' => [[], ['pull_request_state' => 'closed'], 'Closed without a merge', 'neutral', true],
    'waits for setup' => [['blocked_reason' => 'waiting_for_repository'], [], 'Waits for its repository', 'ok', false],
]);

it('keeps a build whose pull request closed while Yak works on it again', function (): void {
    $build = ($this->build)();
    YakTask::factory()->running()->create(['thread_id' => $build->id]);
    ThreadRepository::query()->updateOrCreate(['thread_id' => $build->id, 'repo' => 'acme/app'], ['role' => 'primary', 'sandbox_path' => '/workspace', 'pull_request_number' => 412, 'pull_request_url' => 'https://github.com/acme/app/pull/412', 'pull_request_state' => 'closed']);

    expect(($this->builds)()[0])->toMatchArray(['text' => 'Working, #412', 'isOver' => false]);
});

it('says that the text changed after the build started', function (): void {
    $file = ($this->share)('build.md');
    ($this->start)()->assertSessionHasNoErrors();
    expect(($this->builds)()[0]['text'])->not->toContain('changed');

    $file->versions()->create(['version' => 2, 'size_bytes' => 9, 'content_hash' => 'a', 'created_at' => now()->addMinute()]);
    expect(($this->builds)()[0]['text'])->toContain(', the text changed since');
});

it('counts the sub-threads that build, by the text they name or the only one there is', function (): void {
    ($this->share)('build-api.md');
    Thread::factory()->child($this->idea)->create(['kind' => ThreadKind::Research]);
    Thread::factory()->child($this->idea)->create(['kind' => ThreadKind::Implement]);
    expect(array_column(($this->builds)(), 'request'))->toBe(['build-api.md']);

    ($this->share)('build-site.md');
    Thread::factory()->child($this->idea)->create(['kind' => ThreadKind::Implement, 'brief_files' => ['mockup.html', 'build-site.md']]);
    expect(array_column(($this->builds)(), 'request'))->toBe([null, 'build-site.md']);
});

it('gives a teammate no link to a private build of a shared idea', function (): void {
    $this->idea->update(['visibility' => 'team']);
    ($this->build)();

    expect(($this->builds)(User::factory()->create())[0])->toMatchArray(['id' => null, 'title' => 'Dark invoices']);
});

it('gives a reader who cannot open the repository the same row whatever became of the pull request', function (string $status, string $label): void {
    askGitHubWhoOpensRepositories();
    $reader = User::factory()->create();
    letOpen(Repository::query()->where('slug', 'acme/app')->firstOrFail(), RepositoryPermission::Write, $this->jane);
    letOpen(Repository::workspace(), RepositoryPermission::Write, $this->jane, $reader);
    $this->idea->update(['visibility' => 'team']);
    $build = ($this->build)(['status' => $status, 'visibility' => 'team']);
    YakTask::factory()->success()->create(['thread_id' => $build->id]);

    foreach (['open', 'merged', 'closed'] as $state) {
        ThreadRepository::query()->updateOrCreate(['thread_id' => $build->id, 'repo' => 'acme/app'], ['role' => 'primary', 'sandbox_path' => '/workspace', 'pull_request_number' => 412, 'pull_request_url' => 'https://github.com/acme/app/pull/412', 'pull_request_state' => $state]);

        expect(($this->builds)($reader)[0])->toMatchArray(['id' => null, 'title' => null, 'text' => $label, 'tone' => $label === 'Done' ? 'ok' : 'neutral', 'isOver' => false]);
    }
})->with(['open thread' => ['open', 'Done'], 'closed thread' => ['closed', 'Closed']]);

it('links an older thread only when its request is exactly a text of an idea of the same person', function (): void {
    $file = ($this->share)('build-api.md', "# The API\n\nThe new text.");
    $file->versions()->create(['version' => 2, 'size_bytes' => 9, 'content_hash' => 'a', 'created_at' => now()]);
    Storage::disk('artifacts')->put($file->versionPath(1), "# The API\n\nThe first text.");
    $older = function (string $description, ?User $owner = null, string $mode = 'fix'): Thread {
        $thread = Thread::factory()->private($owner ?? $this->jane)->create(['repo' => 'acme/app']);
        YakTask::factory()->create(['thread_id' => $thread->id, 'description' => $description, 'mode' => $mode]);

        return $thread;
    };
    $first = $older("# The API\r\n\r\nThe first text. [File #1] ");
    $newest = $older("# The API\n\nThe new text.");
    $edited = $older("# The API\n\nThe new text, edited.");
    $foreign = $older("# The API\n\nThe new text.", User::factory()->create());
    $research = $older("# The API\n\nThe new text.", mode: 'research');

    app(LinkOlderIdeaBuilds::class)();
    app(LinkOlderIdeaBuilds::class)();

    expect($first->refresh()->only('idea_thread_id', 'idea_request', 'idea_request_version'))->toBe(['idea_thread_id' => $this->idea->id, 'idea_request' => 'build-api.md', 'idea_request_version' => 1])
        ->and($newest->refresh()->only('idea_thread_id', 'idea_request_version'))->toBe(['idea_thread_id' => $this->idea->id, 'idea_request_version' => 2])
        ->and($edited->refresh()->idea_thread_id)->toBeNull()
        ->and($foreign->refresh()->idea_thread_id)->toBeNull()
        ->and($research->refresh()->idea_thread_id)->toBeNull();
});
