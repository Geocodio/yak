<?php

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Str;

const COMMENT_INPUT = '[data-testid="thread-composer-input"]';

/**
 * A thread Priya started and Jonas can see, with a finished run so the composer is idle.
 *
 * @return array{0: User, 1: User, 2: Thread, 3: string}
 */
function commentThread(): array
{
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread = Thread::factory()->create(['created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id, 'title' => 'Plan the quarterly import review']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $priya->id]);
    // The in-process server answers every later request as the last person signed in, so the thread must be in each person's list.
    YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $jonas->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()->subHour()]);

    app(ThreadParticipants::class)->record($thread, $priya);

    return [$priya, $jonas, $thread, "/threads/{$thread->public_id}"];
}

/** Jonas comments through the product's route, which makes the thread shared. */
function jonasComments(Thread $thread, User $jonas, string $body): void
{
    test()->actingAs($jonas)->postJson(route('threads.comments.store', $thread), ['body' => $body, 'send_key' => (string) Str::uuid()])->assertSuccessful();
}

it('mentions a teammate in a comment of a shared thread, and the comment does not reach Claude', function () {
    [$priya, $jonas, $thread, $url] = commentThread();
    jonasComments($thread, $jonas, 'Hello from Jonas.');
    $runs = TaskRun::query()->count();
    $this->actingAs($priya);

    $page = visit($url)
        ->assertPresent('[data-testid="thread-comment"]')
        ->click('[data-testid="composer-mode-comment"]')
        ->type(COMMENT_INPUT, 'Please check this @jo')
        ->assertPresent("[data-testid=\"mention-option-{$jonas->id}\"]")
        ->keys(COMMENT_INPUT, 'Enter')
        ->assertValue(COMMENT_INPUT, 'Please check this @Jonas Lund ')
        ->keys(COMMENT_INPUT, 'Enter')
        ->assertAttribute('[data-testid="composer-mode-ask"]', 'aria-pressed', 'true')
        ->assertNoJavaScriptErrors();

    // The sent comment joins the other one in the conversation once the server has stored it.
    expect(settled($page, "document.querySelectorAll('[data-testid=\"thread-comment\"]').length === 2", 'true'))->toBeTrue();

    $stored = ThreadComment::query()->where('author_user_id', $priya->id)->firstOrFail();
    expect($stored->mentions)->toContain($jonas->id)
        ->and(TaskRun::query()->count())->toBe($runs);
});
