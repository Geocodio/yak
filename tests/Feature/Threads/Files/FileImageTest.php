<?php

use App\Enums\ThreadSandboxState;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->withoutVite();
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->owner = User::factory()->create();
});

function imageThread(ThreadSandboxState $state = ThreadSandboxState::Running): Thread
{
    $thread = Thread::factory()->private(test()->owner)->create(['sandbox_state' => $state, 'repo' => 'acme/widgets']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets']);

    return $thread;
}

it('serves the working copy of an image with its type and a policy that stops scripts', function (string $path, string $type) {
    $thread = imageThread();
    $this->sandboxes->queueExecResult(Process::result("3\n" . base64_encode('abc') . "\n"));

    $this->actingAs($this->owner)->get(route('threads.files.image', [$thread, 'scope' => 'repo', 'path' => $path]))
        ->assertOk()
        ->assertHeader('Content-Type', $type)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
        ->assertContent('abc');
})->with([
    ['a.png', 'image/png'], ['a/b.JPG', 'image/jpeg'], ['a.gif', 'image/gif'], ['a.webp', 'image/webp'],
    ['a.avif', 'image/avif'], ['logo.svg', 'image/svg+xml'], ['a.ico', 'image/x-icon'], ['a.bmp', 'image/bmp'],
]);

it('measures the target of a symlink against the preview cap, not the link', function () {
    $thread = imageThread();
    $this->sandboxes->queueExecResult(Process::result("3\n" . base64_encode('abc') . "\n"));

    $this->actingAs($this->owner)->get(route('threads.files.image', [$thread, 'scope' => 'repo', 'path' => 'logo.png']))->assertOk();

    expect(last($this->sandboxes->calls)['arguments']['command'][2])->toContain('stat -L -c %s');
});

it('answers with the size alone for an image over the preview cap', function () {
    $thread = imageThread();
    $this->sandboxes->queueExecResult(Process::result("10000001\n\n"));

    $this->actingAs($this->owner)->getJson(route('threads.files.image', [$thread, 'scope' => 'repo', 'path' => 'a.png']))
        ->assertOk()
        ->assertExactJson(['state' => 'too_large', 'size' => 10_000_001]);
});

it('reads the before side from the diff base commit', function () {
    $thread = imageThread();
    ThreadDiff::factory()->for($thread)->create(['base_sha' => str_repeat('a', 40)]);
    $this->sandboxes->queueExecResult(Process::result("3\n" . base64_encode('old') . "\n"));

    $this->actingAs($this->owner)->get(route('threads.files.image', [$thread, 'scope' => 'repo', 'path' => 'a.png', 'side' => 'before']))
        ->assertOk()
        ->assertContent('old');

    $script = last($this->sandboxes->calls)['arguments']['command'][2];
    expect($script)->toContain('git -C')->toContain(str_repeat('a', 40) . ':a.png');
});

it('does not find a before side without a stored diff', function () {
    $thread = imageThread();

    $this->actingAs($this->owner)->get(route('threads.files.image', [$thread, 'scope' => 'repo', 'path' => 'a.png', 'side' => 'before']))->assertNotFound();
});

it('does not find a file that is not an image, or an image that is not there', function () {
    $thread = imageThread();
    $this->actingAs($this->owner)->get(route('threads.files.image', [$thread, 'scope' => 'repo', 'path' => 'a.txt']))->assertNotFound();

    $this->sandboxes->queueExecResult(Process::result('', '', 4));
    $this->actingAs($this->owner)->get(route('threads.files.image', [$thread, 'scope' => 'repo', 'path' => 'gone.png']))->assertNotFound();
});

it('hides the image from a person who cannot see the thread', function () {
    $thread = imageThread();

    $this->actingAs(User::factory()->create())->get(route('threads.files.image', [$thread, 'scope' => 'repo', 'path' => 'a.png']))->assertNotFound();
});

it('answers waking and queues the wake when the sandbox sleeps', function () {
    Queue::fake();
    $thread = imageThread(ThreadSandboxState::Stopped);

    $this->actingAs($this->owner)->getJson(route('threads.files.image', [$thread, 'scope' => 'repo', 'path' => 'a.png']))
        ->assertStatus(409)
        ->assertJsonPath('state', 'waking');

    Queue::assertPushed(WakeThreadSandboxJob::class);
});
