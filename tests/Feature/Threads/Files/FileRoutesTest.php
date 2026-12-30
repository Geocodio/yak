<?php

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadDiffRepository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\DiskSandboxManager;

beforeEach(function () {
    $this->thread = DiskSandboxManager::boot();
    $this->disk = app(SandboxManager::class);
    $this->actingAs(User::factory()->create());
    $this->url = fn (string $route, array $query) => route("threads.files.{$route}", [$this->thread, ...$query]);
});

afterEach(fn () => $this->disk->delete());

it('lists a folder and marks the files the stored diff changed in that repository', function () {
    $this->disk->write('workspace/src/a.ts', 'x');
    $this->disk->write('workspace/site/index.html', 'x');
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/site', 'role' => 'changes', 'sandbox_path' => "{$this->disk->workspace}/site"]);
    $diff = ThreadDiff::factory()->for($this->thread)->create();
    $site = ThreadDiffRepository::factory()->create(['thread_diff_id' => $diff->id, 'repo' => 'acme/site']);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'src/a.ts']);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'src/new.ts', 'status' => 'added']);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'index.html', 'status' => 'added', 'thread_diff_repository_id' => $site->id]);

    $this->getJson(($this->url)('tree', ['scope' => 'repo']))
        ->assertOk()
        ->assertExactJson([
            'state' => 'ready',
            'root' => $this->disk->workspace,
            'entries' => [
                ['name' => 'site', 'path' => 'site', 'isDirectory' => true, 'isWritable' => true, 'size' => null],
                ['name' => 'src', 'path' => 'src', 'isDirectory' => true, 'isWritable' => true, 'size' => null],
            ],
            'changedPaths' => ['src/a.ts', 'src/new.ts'],
            'addedPaths' => ['src/new.ts'],
        ]);

    expect(app(ThreadSandbox::class)->hasOpenSession($this->thread))->toBeTrue();

    $this->getJson(($this->url)('tree', ['scope' => 'repo', 'repo' => 'acme/site']))
        ->assertOk()
        ->assertJsonPath('root', "{$this->disk->workspace}/site")
        ->assertJsonPath('entries.0.path', 'index.html')
        ->assertJsonPath('changedPaths', ['index.html'])
        ->assertJsonPath('addedPaths', ['index.html']);

    $this->getJson(($this->url)('tree', ['scope' => 'sandbox', 'path' => "{$this->disk->workspace}/src"]))
        ->assertOk()
        ->assertJsonPath('entries.0.path', "{$this->disk->workspace}/src/a.ts")
        ->assertJsonPath('changedPaths', [])
        ->assertJsonPath('addedPaths', []);
});

it('returns a file and whether this person can edit it', function () {
    config(['yak.files.max_edit_bytes' => 20]);
    $this->disk->write('workspace/a.txt', 'hi');
    $this->disk->write('workspace/big.txt', str_repeat('a', 21));
    $this->disk->write('workspace/blob.bin', "\0");
    $this->disk->write('workspace/site/a.txt', 'site');
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/site', 'role' => 'changes', 'sandbox_path' => "{$this->disk->workspace}/site"]);

    $show = fn (array $query) => $this->getJson(($this->url)('show', ['scope' => 'repo', ...$query]))->assertOk();

    $show(['path' => 'a.txt'])->assertJsonPath('state', 'ready')->assertJsonPath('content', 'hi')->assertJsonPath('canEdit', true);
    expect(app(ThreadSandbox::class)->hasOpenSession($this->thread))->toBeTrue();
    $show(['path' => 'a.txt', 'repo' => 'acme/widgets'])->assertJsonPath('canEdit', true);
    $show(['path' => 'a.txt', 'repo' => 'acme/site'])->assertJsonPath('content', 'site')->assertJsonPath('canEdit', false);
    $show(['path' => 'big.txt'])->assertJsonPath('canEdit', false);
    $show(['path' => 'blob.bin'])->assertJsonPath('canEdit', false);
    $show(['scope' => 'sandbox', 'path' => '/etc/hosts'])->assertJsonPath('canEdit', false);
});

it('answers a bad request with the reason and runs nothing', function () {
    $this->getJson(($this->url)('show', ['scope' => 'repo', 'path' => '../etc/passwd']))->assertStatus(422)->assertExactJson(['message' => 'The path may not contain "..".']);
    $this->getJson(($this->url)('show', ['scope' => 'sandbox', 'path' => '/proc/version']))
        ->assertForbidden()
        ->assertExactJson(['state' => 'locked', 'title' => "This folder can't be opened", 'message' => 'Running processes keep their secrets here.']);
    $this->getJson(($this->url)('tree', ['scope' => 'nope']))->assertStatus(422)->assertJsonValidationErrors('scope');
    $this->getJson(($this->url)('tree', []))->assertStatus(422)->assertJsonValidationErrors('scope');

    foreach (['tree', 'show', 'image'] as $route) {
        $this->getJson(($this->url)($route, ['scope' => 'repo', 'path' => 'a.png', 'repo' => 'acme/elsewhere']))->assertNotFound();
    }

    $this->getJson(($this->url)('image', ['scope' => 'repo', 'path' => 'a.txt']))->assertNotFound();
    $this->getJson(($this->url)('image', ['scope' => 'repo', 'path' => 'a.png', 'side' => 'before']))->assertNotFound();
    $this->getJson(($this->url)('image', ['scope' => 'sandbox', 'path' => '/a.png', 'side' => 'before']))->assertNotFound();

    expect($this->disk->calls)->toBe([]);
});

it('answers a path error to the app in its own error shape', function () {
    Auth::forgetGuards();
    $headers = phoneHeadersFor(User::factory()->create());
    $content = fn (string $query) => $this->getJson("/api/app/v1/threads/{$this->thread->public_id}/files/content?{$query}", $headers);

    $content('scope=repo&path=../x')->assertStatus(422)->assertExactJson([
        'error' => 'validation_failed',
        'message' => 'The request is not valid.',
        'details' => ['errors' => ['path' => ['The path may not contain "..".']]],
    ]);
    $content('scope=sandbox&path=/proc/version')->assertForbidden()->assertExactJson([
        'error' => 'locked',
        'message' => 'Running processes keep their secrets here.',
        'details' => ['title' => "This folder can't be opened"],
    ]);
});

it('serves an image with its type and a policy that stops scripts in it', function () {
    $types = [
        'a.png' => 'image/png', 'b.JPG' => 'image/jpeg', 'c.jpeg' => 'image/jpeg', 'd.gif' => 'image/gif', 'e.webp' => 'image/webp',
        'f.avif' => 'image/avif', 'g.svg' => 'image/svg+xml', 'h.ico' => 'image/x-icon', 'i.bmp' => 'image/bmp',
    ];

    foreach ($types as $name => $type) {
        $this->disk->write("workspace/{$name}", "bytes of {$name}");
        $this->get(($this->url)('image', ['scope' => 'repo', 'path' => $name]))
            ->assertOk()
            ->assertHeader('Content-Type', $type)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
            ->assertContent("bytes of {$name}");
    }

    expect(app(ThreadSandbox::class)->hasOpenSession($this->thread))->toBeTrue();

    config(['yak.files.max_image_bytes' => 3]);
    $this->getJson(($this->url)('image', ['scope' => 'repo', 'path' => 'a.png']))->assertOk()->assertExactJson(['state' => 'too_large', 'size' => 14]);
});

it('shows the before side of an image from the base commit of its repository', function () {
    $this->disk->write('workspace/a.png', 'primary before');
    $primary = $this->disk->commit();
    $this->disk->write('site/a.png', 'site before');
    $site = $this->disk->commit('site');
    $this->disk->write('workspace/a.png', 'after');
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/site', 'role' => 'changes', 'sandbox_path' => "{$this->disk->root}/site"]);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/undiffed', 'role' => 'changes']);
    $diff = ThreadDiff::factory()->for($this->thread)->create(['base_sha' => $primary]);
    ThreadDiffRepository::factory()->create(['thread_diff_id' => $diff->id, 'repo' => 'acme/site', 'base_sha' => $site]);

    $before = fn (array $query) => $this->get(($this->url)('image', ['scope' => 'repo', 'path' => 'a.png', 'side' => 'before', ...$query]));

    $before([])->assertOk()->assertContent('primary before');
    $before(['repo' => 'acme/widgets'])->assertOk()->assertContent('primary before');
    $before(['repo' => 'acme/site'])->assertOk()->assertContent('site before');
    $before(['repo' => 'acme/undiffed'])->assertNotFound();
    // Only a repository has a before side.
    $before(['scope' => 'sandbox', 'path' => "{$this->disk->workspace}/a.png"])->assertNotFound();
});

it('answers 409 with the state while the sandbox cannot serve files', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    $query = ['scope' => 'repo', 'path' => 'a.png'];

    foreach (['tree', 'show', 'image'] as $route) {
        $this->getJson(($this->url)($route, $query))->assertStatus(409)->assertExactJson(['state' => 'destroyed', 'canRestore' => true]);
    }

    $this->putJson(route('threads.files.update', $this->thread), ['scope' => 'repo', 'path' => 'a.txt', 'content' => 'x', 'base_sha256' => ''])
        ->assertStatus(409)
        ->assertExactJson(['state' => 'destroyed', 'canRestore' => true]);

    $this->thread->update(['repo' => 'unknown']);
    $this->getJson(($this->url)('tree', $query))->assertStatus(409)->assertExactJson(['state' => 'destroyed', 'canRestore' => false]);

    $this->thread->update(['sandbox_state' => ThreadSandboxState::None]);
    $this->getJson(($this->url)('tree', $query))->assertStatus(409)->assertExactJson(['state' => 'not_started', 'waitingForSlot' => false]);

    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed, 'status' => ThreadStatus::Closed]);
    $this->getJson(($this->url)('tree', $query))->assertStatus(409)->assertExactJson(['state' => 'closed_destroyed']);

    expect($this->disk->calls)->toBe([])->and(app(ThreadSandbox::class)->hasOpenSession($this->thread))->toBeFalse();
});

it('tells the thread page whether the person can drive, which decides if the editor is writable', function () {
    $this->withoutVite();

    $this->get(route('threads.show', $this->thread))->assertInertia(fn (Assert $page) => $page->where('canDrive', true));
});
