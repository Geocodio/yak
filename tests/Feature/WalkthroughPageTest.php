<?php

use App\Enums\ConnectionAccess;
use App\Enums\RepositoryPermission;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => Storage::fake('artifacts'));

function taskWithCut(Thread $thread, array $attributes = []): YakTask
{
    $task = YakTask::factory()->create($attributes + ['thread_id' => $thread->id, 'source' => 'github', 'pr_url' => 'https://github.com/acme/app/pull/7']);
    Artifact::factory()->for($task, 'task')->create(['type' => 'video_cut', 'role' => 'cut', 'filename' => 'reviewer-cut.mp4', 'disk_path' => "{$task->id}/reviewer-cut.mp4"]);
    Storage::disk('artifacts')->put("{$task->id}/reviewer-cut.mp4", '0123456789');

    return $task;
}

it('plays the walkthrough of a private thread for a signed-in user outside it', function () {
    $thread = Thread::factory()->private(User::factory()->create())->create(['title' => 'Secret thread title']);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/app', 'pull_request_url' => 'https://github.com/acme/app/pull/7', 'pull_request_number' => 7, 'pull_request_title' => 'Add the map']);
    $task = taskWithCut($thread);
    $thumbnail = Artifact::factory()->for($task, 'task')->create(['type' => 'video_thumbnail', 'role' => 'thumbnail', 'filename' => 't.png', 'disk_path' => "{$task->id}/t.png"]);
    VideoMetric::factory()->create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_RENDERED, 'duration_seconds' => 88.0]);

    $this->actingAs(User::factory()->create())
        ->get(route('walkthroughs.show', $task))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Walkthroughs/Show')
            ->where('title', 'Add the map')
            ->where('pullRequestUrl', 'https://github.com/acme/app/pull/7')
            ->where('posterUrl', $thumbnail->publicUrl())
            ->where('durationLabel', '1:28')
            ->has('videoUrl')
            ->missing('threadTitle'));
});

it('never exposes the thread title or the task description', function () {
    $thread = Thread::factory()->create(['title' => 'Secret thread title']);
    $task = taskWithCut($thread, ['description' => 'Secret task description']);

    $response = $this->actingAs(User::factory()->create())->get(route('walkthroughs.show', $task))->assertOk();

    expect($response->getContent())->not->toContain('Secret thread title')->not->toContain('Secret task description');
    $response->assertInertia(fn (Assert $page) => $page->where('title', 'Pull request #7')->where('posterUrl', null)->where('durationLabel', null));
});

it('answers 404 on the page and the video of a task without a cut', function () {
    $task = YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id, 'source' => 'github']);
    $this->actingAs(User::factory()->create());

    $this->get(route('walkthroughs.show', $task))->assertNotFound();
    $this->get(route('walkthroughs.video', $task))->assertNotFound();
});

it('hides the walkthrough of a private thread without a pull request from a non-member', function () {
    $owner = User::factory()->create();
    $task = taskWithCut(Thread::factory()->private($owner)->create(), ['pr_url' => null]);

    $this->actingAs(User::factory()->create())->get(route('walkthroughs.show', $task))->assertNotFound();
    $this->actingAs($owner)->get(route('walkthroughs.show', $task))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Walkthroughs/Show')->where('title', 'Walkthrough')->where('pullRequestUrl', null));
});

it('sends a guest to the login page from the page and the video', function (bool $isPrivate, ?string $prUrl) {
    $thread = $isPrivate ? Thread::factory()->private(User::factory()->create())->create() : Thread::factory()->create();
    $task = taskWithCut($thread, ['pr_url' => $prUrl]);

    $this->get(route('walkthroughs.show', $task))->assertRedirect(route('login'));
    $this->get(route('walkthroughs.video', $task))->assertRedirect(route('login'));
})->with([
    'team thread' => [false, 'https://github.com/acme/app/pull/7'],
    'private thread' => [true, null],
    'private thread with a pull request' => [true, 'https://github.com/acme/app/pull/7'],
]);

it('streams the video of a private thread with a pull request to a non-member through the page prop', function () {
    $task = taskWithCut(Thread::factory()->private(User::factory()->create())->create());
    $viewer = User::factory()->create();
    $videoUrl = null;

    $this->actingAs($viewer)->get(route('walkthroughs.show', $task))->assertInertia(function (Assert $page) use (&$videoUrl) {
        $videoUrl = $page->toArray()['props']['videoUrl'];
        $page->where('videoUrl', fn ($url) => str_contains($url, '/video'));
    });

    $response = $this->actingAs($viewer)->get($videoUrl)->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('video/');
});

it('answers a range request on the video with 206, and 404 once the file is gone', function () {
    $task = taskWithCut(Thread::factory()->create());
    $this->actingAs(User::factory()->create());

    $this->get(route('walkthroughs.video', $task), ['Range' => 'bytes=2-5'])
        ->assertStatus(206)
        ->assertHeader('Content-Range', 'bytes 2-5/10');

    Storage::disk('artifacts')->delete("{$task->id}/reviewer-cut.mp4");
    $this->get(route('walkthroughs.video', $task))->assertNotFound();
});

it('hides the video of a private thread without a pull request from a non-member only', function () {
    $owner = User::factory()->create();
    $task = taskWithCut(Thread::factory()->private($owner)->create(), ['pr_url' => null]);

    $this->actingAs(User::factory()->create())->get(route('walkthroughs.video', $task))->assertNotFound();
    $this->actingAs($owner)->get(route('walkthroughs.video', $task))->assertOk();
});

it('keeps the walkthrough of a private thread that read a sensitive connection from people it is not for', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    $task = taskWithCut($thread);
    $connection = Connection::factory()->create(['access' => ConnectionAccess::Chosen, 'is_sensitive' => true]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $thread->id, 'connection_id' => $connection->id]);

    $this->actingAs(User::factory()->create())->get(route('walkthroughs.show', $task))->assertNotFound();
    $this->actingAs($owner)->get(route('walkthroughs.show', $task))->assertOk();
});

it('hides the walkthrough from a person who cannot open the repository on GitHub', function (bool $hasThread) {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/app']);
    [$member, $stranger] = User::factory()->count(2)->create()->all();
    letOpen($repository, RepositoryPermission::Read, $member);
    $task = taskWithCut(Thread::factory()->create(['repo' => 'acme/app']), ['repo' => 'acme/app']);
    if (! $hasThread) {
        $task->forceFill(['thread_id' => null])->saveQuietly();
    }

    $this->actingAs($stranger)->get(route('walkthroughs.show', $task))->assertNotFound();
    $this->actingAs($stranger)->get(route('walkthroughs.video', $task))->assertNotFound();
    $this->actingAs($member)->get(route('walkthroughs.video', $task))->assertOk();
})->with(['task in a thread' => true, 'task without a thread' => false]);
