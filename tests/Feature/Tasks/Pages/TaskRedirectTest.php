<?php

use App\Enums\TaskMode;
use App\Enums\ThreadStatus;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => $this->actingAs(User::factory()->create()));

function tasksG6TaskOn(Thread $thread, array $attributes = []): YakTask
{
    return YakTask::factory()->create(['thread_id' => $thread->id, ...$attributes]);
}

it('redirects a work task to its thread for good, carrying only the walkthrough time and repository', function () {
    $thread = Thread::factory()->create();
    $task = tasksG6TaskOn($thread);

    $this->get(route('tasks.show', $task) . '?t=95&repo=acme%2Fwidgets&tab=activity&run=3&attempt=2&before=4&after=5&log=8')
        ->assertStatus(301)
        ->assertRedirect(route('threads.show', $thread) . '?walkthrough=95&repo=acme%2Fwidgets');
    $this->get('/tasks/' . $task->id)->assertStatus(301)->assertRedirect(route('threads.show', $thread));
});

it('leads a widget only to an open thread, for its task and for the thread itself', function () {
    $thread = Thread::factory()->create();
    $task = tasksG6TaskOn($thread);
    $links = [route('tasks.show', [$task, 'if_open' => 1]), route('threads.show', [$thread, 'if_open' => 1])];

    foreach ($links as $link) {
        $this->get($link)->assertStatus(302)->assertRedirect(route('threads.show', $thread));
    }

    $thread->update(['status' => ThreadStatus::Closed]);

    foreach ($links as $link) {
        $this->get($link)->assertStatus(302)->assertRedirect(route('home'));
    }
});

it('keeps the log of a legacy conversation in the redirect', function () {
    $root = YakTask::factory()->create(['thread_id' => null]);
    $legacy = Thread::factory()->closed()->create(['is_legacy' => true, 'legacy_root_task_id' => $root->id]);
    $root->forceFill(['thread_id' => $legacy->id])->save();

    $this->get(route('tasks.show', $root) . '?log=9')->assertStatus(301)->assertRedirect(route('threads.show', $legacy) . '?log=9');
});

it('redirects reviews and repository runs to their own pages without creating a thread', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    $review = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_number' => 42, 'thread_id' => null]);
    $setup = YakTask::factory()->create(['mode' => TaskMode::Setup, 'repo' => 'acme/widgets', 'thread_id' => null]);

    $this->get(route('tasks.show', $review) . '?log=3&t=4')->assertStatus(301)
        ->assertRedirect(route('pr-reviews.for-pr', ['acme/widgets', 42]) . '#run-' . $review->public_id);
    $this->get(route('tasks.show', $setup))->assertStatus(301)->assertRedirect(route('repos.runs.show', [$repository, $setup]));
    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('answers 404 for tasks without a page and for unknown ones', function () {
    $thread = Thread::factory()->create();
    $deleted = tasksG6TaskOn($thread);
    $thread->delete();
    $review = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_number' => null, 'pr_url' => 'https://example.test/change/abc']);
    $setup = YakTask::factory()->create(['mode' => TaskMode::Setup, 'repo' => 'gone/repo']);

    foreach ([$deleted->public_id, $review->public_id, $setup->public_id, 'zzzzzzzz', '987654'] as $task) {
        $this->get("/tasks/{$task}")->assertNotFound();
    }
    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('sends another person on a private thread to the page that takes an access request, but never by number or for a review', function () {
    $thread = Thread::factory()->private()->create(['title' => 'Quarterly layoff plan']);
    $task = tasksG6TaskOn($thread);
    $review = tasksG6TaskOn(Thread::factory()->private()->create(), ['mode' => TaskMode::Review, 'pr_number' => 4]);

    $this->get('/tasks/' . $task->public_id)->assertStatus(302)->assertRedirect(route('threads.show', $thread));
    $this->get('/tasks/' . $task->id)->assertNotFound()->assertHeaderMissing('Location');
    $this->get('/tasks/' . $review->public_id)->assertNotFound()->assertHeaderMissing('Location');
    $this->followingRedirects()->get('/tasks/' . $task->public_id)->assertForbidden()->assertDontSee('Quarterly layoff plan');
});

it('gives nothing away about a private thread of a repository the viewer cannot open', function () {
    askGitHubWhoOpensRepositories();
    Repository::factory()->create(['slug' => 'acme/payroll', 'people_read_at' => now()]);
    $task = tasksG6TaskOn(Thread::factory()->private()->create(['repo' => 'acme/payroll']), ['repo' => 'acme/payroll']);

    $this->get('/tasks/' . $task->public_id)->assertNotFound()->assertHeaderMissing('Location');
});

it('redirects the owner and a person the thread is shared with', function (bool $isOwner) {
    $person = User::factory()->create();
    $thread = Thread::factory()->private($isOwner ? $person : null)->create();
    if (! $isOwner) {
        ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $person->id]);
    }
    $task = tasksG6TaskOn($thread);

    $this->actingAs($person)->get('/tasks/' . $task->id)->assertStatus(301)->assertRedirect(route('threads.show', $thread));
})->with(['owner' => true, 'guest of the thread' => false]);

it('sends a signed-out person to the login page', function (string $route) {
    $task = YakTask::factory()->create();
    auth()->logout();

    $this->get(route($route, $route === 'tasks.show' ? $task : []))->assertRedirect(route('login'));
})->with(['tasks.show', 'tasks']);

it('redirects the old task log tabs to where they live now', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    $redirects = [
        [[], route('threads.log')],
        [['repo' => 'acme/widgets', 'status' => 'failed', 'page' => 2], route('threads.log', ['repo' => 'acme/widgets'])],
        [['tab' => 'reviews'], route('pr-reviews')],
        [['tab' => 'setup', 'repo' => 'acme/widgets'], route('repos.runs.index', ['repository' => $repository, 'kind' => 'setup'])],
        [['tab' => 'setup'], route('repos')],
        [['tab' => 'setup', 'repo' => 'gone/repo'], route('repos')],
    ];

    foreach ($redirects as [$query, $target]) {
        $this->get(route('tasks', $query))->assertStatus(301)->assertRedirect($target);
    }
});

it('gives a waiting old conversation its thread when its link is opened, and reuses it', function () {
    $this->withoutVite();
    $root = YakTask::factory()->success()->create(['thread_id' => null, 'repo' => 'acme/widgets']);
    $followUp = YakTask::factory()->awaitingClarification()->withClarificationQuestions()->create(['thread_id' => null, 'parent_task_id' => $root->id, 'repo' => 'acme/widgets']);

    $response = $this->get(route('tasks.show', $followUp))->assertStatus(301);

    $thread = Thread::query()->withoutGlobalScopes()->sole();
    expect($root->fresh()->thread_id)->toBe($thread->id)->and($followUp->fresh()->thread_id)->toBe($thread->id);
    $response->assertRedirect(route('threads.show', $thread));

    $this->get(route('tasks.show', $root))->assertStatus(301)->assertRedirect(route('threads.show', $thread));
    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(1);

    $this->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('question.taskId', $followUp->public_id)->has('question.questions'));
});

it('builds no thread for a follow-up of a conversation the viewer cannot see', function () {
    $private = Thread::factory()->private(User::factory()->create())->create();
    $root = tasksG6TaskOn($private, ['status' => 'success']);
    $followUp = YakTask::factory()->awaitingClarification()->create(['thread_id' => null, 'parent_task_id' => $root->id]);

    $this->get(route('tasks.show', $followUp))->assertNotFound();

    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(1)->and($followUp->fresh()->thread_id)->toBeNull();
});
