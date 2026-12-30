<?php

use App\DataTransferObjects\PreviewManifest;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Models\BranchDeployment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\EnvironmentNote;
use App\Services\Threads\Preview\ThreadPreviewActivity;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\Preview\ThreadPreviewManifestReader;
use App\Services\Threads\ThreadSandbox;
use App\Support\Markdown;
use App\YakPromptBuilder;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $this->hosts = app(ThreadPreviewHosts::class);
});

it('assigns each thread one host of its own that no branch deployment uses', function () {
    BranchDeployment::factory()->running()->create(['hostname' => 't-aaaaaaaaaa.yak.example.com']);
    $thread = Thread::factory()->create();
    Str::createRandomStringsUsingSequence(['AAAAAAAAAA', 'bbbbbbbbbb']);

    $host = $this->hosts->hostnameFor($thread);
    Str::createRandomStringsNormally();

    expect($host)->toBe('t-bbbbbbbbbb.yak.example.com')
        ->and($this->hosts->hostnameFor($thread->fresh()))->toBe($host)
        ->and($this->hosts->threadForHost(strtoupper($host))?->id)->toBe($thread->id)
        ->and($this->hosts->urlFor($thread))->toBe("https://{$host}/")
        ->and($this->hosts->urlFor($thread, '/a?b=1'))->toBe("https://{$host}/a?b=1");
});

it('finds no thread for a host that is not a thread preview host', function (string $host) {
    Thread::factory()->create(['preview_hostname' => 't-host000001.yak.example.com']);

    expect($this->hosts->threadForHost($host))->toBeNull();
})->with(['t-nope000000.yak.example.com', 'foo.yak.example.com', 't-host000001.example.org']);

it('reads the manifest of the primary repository only', function () {
    $thread = previewSandboxThread();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/extra', 'role' => 'context', 'sandbox_path' => '/workspace/extra']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'role' => 'primary', 'sandbox_path' => '/workspace/main/']);
    queueSandboxOutput("port: 5173\ncold_start: npm run dev\nhealth_probe_path: /up\n");

    $result = app(ThreadPreviewManifestReader::class)->read($thread);

    expect($result->status)->toBe('found')
        ->and([$result->manifest->port, $result->manifest->coldStart, $result->manifest->healthProbePath])->toBe([5173, 'npm run dev', '/up'])
        ->and(array_column(array_column(app(SandboxManager::class)->calls, 'arguments'), 'command'))->toBe([['cat', '/workspace/main/.yak/preview.yml']]);
});

it('tells a missing manifest from a broken one', function (string $output, int $exitCode, string $status, ?string $error) {
    queueSandboxOutput($output, $exitCode);

    $result = app(ThreadPreviewManifestReader::class)->read(previewSandboxThread());

    expect($result->status)->toBe($status)->and($result->manifest)->toBeNull();
    $error === null ? expect($result->error)->toBeNull() : expect($result->error)->toContain($error);
})->with([['', 1, 'missing', null], ["port: [unclosed\n", 0, 'invalid', 'preview.yml']]);

it('names the preview address in the notes of a restored sandbox', function () {
    $thread = previewSandboxThread(['preview_hostname' => 't-host000001.yak.example.com']);
    queueSandboxOutput("port: 3000\ncold_start: bin/serve\nhealth_probe_path: /up\n");

    $sections = app(EnvironmentNote::class)->sectionsForRestore($thread, [], false, null);

    expect($sections['Preview'])->toBe('The dev server for this thread is served at https://t-host000001.yak.example.com/. You may restart it; the health probe is /up.');
});

it('has no preview notes without a preview', function (array $attributes, int $exitCode) {
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\n", $exitCode);

    expect($this->hosts->environmentSection(previewSandboxThread($attributes)))->toBeNull();
})->with([
    'a local machine' => [['owner_side' => 'device'], 0],
    'a sleeping sandbox' => [['sandbox_state' => ThreadSandboxState::Paused], 0],
    'no manifest' => [[], 1],
]);

it('keeps the sandbox awake for the activity window after a preview request', function (int $minutes, array $operations) {
    config(['yak.threads.preview_activity_minutes' => 5]);
    $thread = previewSandboxThread(['last_activity_at' => now()->subHours(3)]);

    app(ThreadPreviewActivity::class)->record($thread);
    expect($thread->fresh()->last_activity_at->equalTo(now()))->toBeTrue();

    $this->travel($minutes)->minutes();
    app(ThreadSandbox::class)->pauseIfIdle($thread);

    expect(array_column(app(SandboxManager::class)->calls, 'operation'))->toBe($operations);
})->with([[4, []], [6, ['pause']]]);

it('writes the time of the last preview request at most every 30 seconds', function () {
    $thread = previewSandboxThread();
    $activity = app(ThreadPreviewActivity::class);
    $start = now();
    $activity->record($thread);

    $this->travel(10)->seconds();
    $activity->record($thread);
    expect($thread->fresh()->preview_last_request_at->equalTo($start))->toBeTrue();

    $this->travel(21)->seconds();
    $activity->record($thread);
    expect($thread->fresh()->preview_last_request_at->equalTo(now()))->toBeTrue();
});

it('counts a request on a sub-thread that shares the container', function () {
    config(['yak.threads.preview_activity_minutes' => 5]);
    $parent = previewSandboxThread();
    $child = Thread::factory()->child($parent)->create(['sandbox_container' => $parent->sandbox_container, 'sandbox_state' => ThreadSandboxState::Running]);
    app(ThreadPreviewActivity::class)->record($child);

    expect(app(ThreadPreviewActivity::class)->isActive($parent))->toBeTrue()
        ->and(app(ThreadPreviewActivity::class)->isActive(previewSandboxThread()))->toBeFalse();
});

it('never pauses a running turn, with or without preview requests', function () {
    $thread = previewSandboxThread();
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);

    $this->travel(30)->minutes();
    app(ThreadSandbox::class)->pauseIfIdle($thread);

    expect(app(SandboxManager::class)->calls)->toBe([]);
});

it('tells Claude to link preview pages with the preview scheme, and keeps such a link in rendered Markdown', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);

    expect(YakPromptBuilder::threadSystemPrompt($task, $thread))->toContain('PREVIEW PAGES')->toContain('(preview:/pricing)')
        ->and(Markdown::toHtml('Check [/pricing.md](preview:/pricing.md) first.'))->toContain('<a href="preview:/pricing.md">/pricing.md</a>');
});

it('writes declared apps back without their default values', function () {
    $manifest = PreviewManifest::fromArray(['port' => 3000, 'health_probe_path' => '/up', 'apps' => [
        ['name' => 'web', 'default' => true],
        ['name' => 'admin', 'port' => 3001, 'path' => '/admin'],
    ]]);

    expect($manifest->toArray()['apps'])->toBe([
        ['name' => 'web', 'default' => true, 'port' => 3000],
        ['name' => 'admin', 'port' => 3001, 'path' => '/admin'],
    ]);
});
