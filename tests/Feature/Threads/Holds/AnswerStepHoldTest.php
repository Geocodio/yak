<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\StepHoldKind;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * @return array{0: Thread, 1: User}
 */
function holdWorld(string $access = 'write'): array
{
    Http::preventStrayRequests();
    $repository = Repository::factory()->create();
    $dana = User::factory()->create(['github_id' => 501, 'name' => 'Dana Scully']);
    $thread = Thread::factory()->create(['repo' => $repository->slug, 'owner_user_id' => $dana->id, 'created_by_user_id' => $dana->id]);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $dana), $access);

    return [$thread, $dana];
}

/** @param  list<array{string, ?string}>  $sent */
function expectSent(&$sent): void
{
    $sent = [];
    test()->mock(ThreadMessageSender::class)->shouldReceive('send')->andReturnUsing(function ($thread, $user, ThreadMessageInput $input) use (&$sent) {
        $sent[] = [$input->text, $input->intent];

        return new ThreadMessageResult('sent', null, null);
    });
}

function answerUrl(Thread $thread, StepHold $hold): string
{
    return route('threads.holds.answer', [$thread, $hold]);
}

it('sends the reply, closes every open hold and keeps one allowance for allow similar', function () {
    [$thread, $dana] = holdWorld();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);
    $other = StepHold::factory()->create(['thread_id' => $thread->id]);
    expectSent($sent);

    $this->actingAs($dana)->postJson(answerUrl($thread, $hold), ['answer' => 'allow_similar', 'scope' => '  Push to branches that start with yak/.  '])->assertNoContent();

    expect($sent)->toBe([['For the rest of this thread you may push to branches that start with yak/.', 'held_step']])
        ->and(ThreadAllowance::query()->count())->toBe(1)
        ->and(ThreadAllowance::query()->first()->scope)->toBe('Push to branches that start with yak/.');

    foreach ([$hold, $other] as $row) {
        expect($row->refresh()->answer->value)->toBe('allow_similar')->and($row->reply_sent_at)->not->toBeNull();
    }
});

it('sends the exact reply of the other answers', function (string $answer, string $text) {
    [$thread, $dana] = holdWorld();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);
    expectSent($sent);

    $this->actingAs($dana)->postJson(answerUrl($thread, $hold), ['answer' => $answer])->assertNoContent();

    expect($sent)->toBe([[$text, 'held_step']])->and(ThreadAllowance::query()->count())->toBe(0);
})->with([['allow_once', 'Go on'], ['dont_allow', "Don't do that."]]);

it('answers 409 when the hold is already answered by someone else', function () {
    [$thread, $dana] = holdWorld();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => 'allow_once', 'answered_at' => now(), 'answered_by_user_id' => User::factory()->create()->id]);
    expectSent($sent);

    $this->actingAs($dana)->postJson(answerUrl($thread, $hold), ['answer' => 'allow_once'])->assertStatus(409);

    expect($sent)->toBe([]);
});

it('sends again when the same person retries an answer whose reply never went out', function () {
    [$thread, $dana] = holdWorld();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);
    $calls = 0;
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->twice()->andReturnUsing(function () use (&$calls) {
        if (++$calls === 1) {
            throw new RuntimeException('down');
        }

        return new ThreadMessageResult('sent', null, null);
    });

    $this->actingAs($dana)->postJson(answerUrl($thread, $hold), ['answer' => 'allow_once'])->assertStatus(500);
    expect($hold->refresh()->answer)->not->toBeNull()->and($hold->reply_sent_at)->toBeNull();

    $this->actingAs($dana)->postJson(answerUrl($thread, $hold), ['answer' => 'allow_once'])->assertNoContent();
    $this->actingAs($dana)->postJson(answerUrl($thread, $hold), ['answer' => 'allow_once'])->assertStatus(409);
});

it('rejects a scope that is empty, blank, too long or has a line break', function (?string $scope) {
    [$thread, $dana] = holdWorld();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    $this->actingAs($dana)->postJson(answerUrl($thread, $hold), ['answer' => 'allow_similar', 'scope' => $scope])->assertUnprocessable();

    expect($hold->refresh()->answer)->toBeNull();
})->with(['empty' => [''], 'spaces' => ['   '], 'long' => [str_repeat('a', 201)], 'newline' => ["push\nnow"], 'only a period' => [' . '], 'line separator' => ["push\u{2028}now"]]);

it('rejects similar for a safety check and any answer for a blocked step', function () {
    [$thread, $dana] = holdWorld();
    $safety = StepHold::factory()->create(['thread_id' => $thread->id, 'kind' => StepHoldKind::SafetyCheck]);
    $blocked = StepHold::factory()->create(['thread_id' => $thread->id, 'kind' => StepHoldKind::Blocked]);

    $this->actingAs($dana)->postJson(answerUrl($thread, $safety), ['answer' => 'allow_similar', 'scope' => 'x'])->assertUnprocessable();
    $this->actingAs($dana)->postJson(answerUrl($thread, $blocked), ['answer' => 'allow_once'])->assertUnprocessable();
});

it('refuses a person whose write access is not known to be write', function (string $access) {
    [$thread, $dana] = holdWorld($access);
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    $this->actingAs($dana)->postJson(answerUrl($thread, $hold), ['answer' => 'allow_once'])->assertForbidden();

    expect($hold->refresh()->answer)->toBeNull();
})->with(['read', 'checking']);

it('names the first names of people who can answer, owner first', function () {
    [$thread, $dana] = holdWorld();
    $sam = User::factory()->create(['github_id' => 502, 'name' => 'Sam Rivera']);
    $lee = User::factory()->create(['github_id' => 503, 'name' => 'Lee Chen']);
    $repository = Repository::query()->where('slug', $thread->repo)->firstOrFail();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $sam), 'write');
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $lee), 'read');
    foreach ([$sam, $lee] as $position => $person) {
        $thread->participants()->create(['user_id' => $person->id, 'position' => $position + 1, 'first_acted_at' => now()]);
    }

    expect(HoldAnswerers::names($thread))->toBe(['Dana', 'Sam']);
});

it('claims the reply before sending, and releases the claim when sending fails', function () {
    [$thread, $dana] = holdWorld();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);
    $claimedWhileSending = null;
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturnUsing(function () use ($hold, &$claimedWhileSending) {
        $claimedWhileSending = $hold->fresh()->reply_sent_at !== null;

        throw new RuntimeException('down');
    });

    $this->actingAs($dana)->postJson(answerUrl($thread, $hold), ['answer' => 'allow_once'])->assertStatus(500);

    expect($claimedWhileSending)->toBeTrue()->and($hold->refresh()->reply_sent_at)->toBeNull();
});

it('does not take a hold answer intent from the public message endpoint', function () {
    [$thread, $dana] = holdWorld();

    foreach (['held_step', 'allowed_list'] as $intent) {
        $this->actingAs($dana)->postJson(route('threads.messages.store', $thread), ['message' => 'Go on', 'intent' => $intent])->assertUnprocessable();
    }
});

it('warms the write access of a viewer of a thread with an open hold without calling GitHub', function () {
    $this->withoutVite();
    Http::preventStrayRequests();
    Queue::fake();
    $repository = Repository::factory()->create();
    $sam = User::factory()->create(['github_id' => 777]);
    $thread = Thread::factory()->create(['repo' => $repository->slug, 'owner_user_id' => $sam->id, 'created_by_user_id' => $sam->id]);
    StepHold::factory()->create(['thread_id' => $thread->id]);

    $this->actingAs($sam)->get("/threads/{$thread->public_id}")->assertOk();

    Queue::assertPushed(RefreshRemoteReadJob::class);
});
