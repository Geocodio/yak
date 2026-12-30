<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\StepHoldAnswer;
use App\Enums\StepHoldKind;
use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Http\Middleware\EnsureThreadDriveRights;
use App\Http\Requests\Threads\AnswerStepHoldRequest;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Models\ThreadSession;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

require_once __DIR__ . '/../../../Support/HoldHelpers.php';

beforeEach(function () {
    freezeTestClock();
    [$this->thread, $this->dana] = holdWorld();
    $this->hold = StepHold::factory()->create(['thread_id' => $this->thread->id]);
    $this->sent = new ArrayObject;
});

/** Records what the answer sends to Claude; `$then` can throw, or answer another result. */
function holdRewriteSender(object $test, ?Closure $then = null): void
{
    $sent = $test->sent;
    test()->mock(ThreadMessageSender::class)->shouldReceive('send')->andReturnUsing(function ($thread, $user, ThreadMessageInput $input) use ($sent, $then) {
        $sent[] = $input;

        return ($then === null ? null : $then($input)) ?? new ThreadMessageResult('sent', null, null);
    });
}

/**
 * Posts an answer as Dana, or `$as`, naming every open step unless the payload says which were shown.
 *
 * @param  array<string, mixed>  $payload
 */
function holdRewriteAnswer(object $test, array $payload, ?User $as = null, ?StepHold $hold = null, ?Thread $thread = null): TestResponse
{
    $thread ??= $test->thread;
    $payload += ['hold_ids' => StepHold::query()->where('thread_id', $thread->id)->whereNull('answer')->pluck('public_id')->all()];

    return $test->actingAs($as ?? $test->dana)->postJson(route('threads.holds.answer', [$thread, $hold ?? $test->hold]), $payload);
}

it('closes every open step of this thread only, binds them to the reply and keeps one allowance for allow similar', function () {
    $other = StepHold::factory()->create(['thread_id' => $this->thread->id]);
    $elsewhere = StepHold::factory()->create();
    $session = ThreadSession::factory()->create(['thread_id' => $this->thread->id]);
    holdRewriteSender($this);

    holdRewriteAnswer($this, ['answer' => 'allow_similar', 'scope' => '  Push to branches that start with yak/.  '])->assertNoContent()->assertContent('');

    $input = $this->sent[0];
    expect($this->sent)->toHaveCount(1)
        ->and($input->text)->toBe('For the rest of this thread you may push to branches that start with yak/.')
        ->and($input->intent)->toBe('held_step')
        ->and($input->isHoldAnswer)->toBeTrue()
        ->and(ThreadAllowance::query()->sole())
        ->scope->toBe('Push to branches that start with yak/.')
        ->user_id->toBe($this->dana->id)
        ->step_hold_id->toBe($this->hold->id)
        ->thread_session_id->toBe($session->id)
        ->and($elsewhere->refresh()->answer)->toBeNull();

    foreach ([$this->hold, $other] as $row) {
        expect($row->refresh())->answer->toBe(StepHoldAnswer::AllowSimilar)
            ->answered_by_user_id->toBe($this->dana->id)
            ->reply_message_uuid->toBe($input->answerUuid)
            ->reply_sent_at->toBeNull();
    }
});

it('sends the exact reply of the other answers, stores its message and allows nothing more', function (string $answer, string $text) {
    $message = ThreadTurnMessage::factory()->create();
    holdRewriteSender($this, fn () => new ThreadMessageResult('sent', $message->uuid, null));

    holdRewriteAnswer($this, ['answer' => $answer])->assertNoContent();

    expect($this->sent[0]->text)->toBe($text)
        ->and($this->hold->refresh()->reply_message_id)->toBe($message->id)
        ->and(ThreadAllowance::query()->count())->toBe(0);
})->with([['allow_once', 'Go on'], ['dont_allow', "Don't do that."]]);

it('refuses a person whose write access is not freshly known to be write', function (string $access) {
    $key = GitHubWriteAccess::readKey(Repository::query()->where('slug', $this->thread->repo)->sole(), $this->dana);

    match ($access) {
        'read' => RemoteRead::put($key, 'read'),
        'stale' => $this->travel(11)->minutes(),
        'unlinked' => $this->dana->forceFill(['github_id' => null])->save(),
    };
    holdRewriteSender($this);

    holdRewriteAnswer($this, ['answer' => 'allow_once'])->assertForbidden();

    expect($this->sent)->toHaveCount(0)
        ->and($this->hold->refresh()->answer)->toBeNull();
})->with(['read', 'stale', 'unlinked']);

it('hides a step of another thread and a thread the person cannot see', function () {
    $sam = User::factory()->create();
    $elsewhere = StepHold::factory()->create();

    // Sam may answer nothing here, so a 403 would say the step exists.
    holdRewriteAnswer($this, ['answer' => 'allow_once'], $sam, $elsewhere)->assertNotFound();

    $this->thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    holdRewriteAnswer($this, ['answer' => 'allow_once'], $sam)->assertNotFound();

    expect($elsewhere->refresh()->answer)->toBeNull()
        ->and($this->hold->refresh()->answer)->toBeNull();
});

it('rejects an answer no person can give, a missing list of shown steps and an unusable scope', function (array $payload, string $field) {
    holdRewriteSender($this);

    holdRewriteAnswer($this, $payload)->assertJsonValidationErrorFor($field);

    expect($this->sent)->toHaveCount(0)
        ->and($this->hold->refresh()->answer)->toBeNull();
})->with([
    'ended' => [['answer' => 'ended'], 'answer'],
    'replied' => [['answer' => 'replied'], 'answer'],
    'no shown steps' => [['answer' => 'allow_once', 'hold_ids' => []], 'hold_ids'],
    'no scope' => [['answer' => 'allow_similar'], 'scope'],
    'spaces' => [['answer' => 'allow_similar', 'scope' => '   '], 'scope'],
    'only a period' => [['answer' => 'allow_similar', 'scope' => ' . '], 'scope'],
    'too long' => [['answer' => 'allow_similar', 'scope' => str_repeat('a', 201)], 'scope'],
    'two lines' => [['answer' => 'allow_similar', 'scope' => "push\nand delete"], 'scope'],
    'a line separator' => [['answer' => 'allow_similar', 'scope' => "push\u{2028}and delete"], 'scope'],
]);

it('takes no allowance for a safety check and no answer for a blocked step', function (StepHoldKind $kind, string $answer) {
    $this->hold->forceFill(['kind' => $kind])->save();
    holdRewriteSender($this);

    holdRewriteAnswer($this, ['answer' => $answer, 'scope' => 'push'])->assertJsonValidationErrorFor('answer');

    expect($this->sent)->toHaveCount(0)
        ->and(ThreadAllowance::query()->count())->toBe(0);
})->with([
    'similar for a safety check' => [StepHoldKind::SafetyCheck, 'allow_similar'],
    'once for a blocked step' => [StepHoldKind::Blocked, 'allow_once'],
]);

it('refuses allow similar when a safety check is among the other steps it would answer', function () {
    StepHold::factory()->create(['thread_id' => $this->thread->id, 'kind' => StepHoldKind::SafetyCheck]);
    holdRewriteSender($this);

    holdRewriteAnswer($this, ['answer' => 'allow_similar', 'scope' => 'push'])->assertStatus(422);

    expect($this->sent)->toHaveCount(0)
        ->and(ThreadAllowance::query()->count())->toBe(0)
        ->and(StepHold::query()->whereNull('answer')->count())->toBe(2);
});

it('answers 409 to a step somebody already answered', function () {
    $this->hold->forceFill(['answer' => StepHoldAnswer::AllowOnce, 'answered_at' => now()])->save();
    holdRewriteSender($this);

    holdRewriteAnswer($this, ['answer' => 'allow_once', 'hold_ids' => [$this->hold->public_id]])->assertStatus(409)->assertJsonPath('message', 'This step was already answered.');

    expect($this->sent)->toHaveCount(0);
});

it('answers 409 when a step opened that the person was not shown', function () {
    $later = StepHold::factory()->create(['thread_id' => $this->thread->id]);
    holdRewriteSender($this);

    holdRewriteAnswer($this, ['answer' => 'allow_once', 'hold_ids' => [$this->hold->public_id]])->assertStatus(409)->assertJsonPath('message', 'The held steps changed.');

    expect($this->sent)->toHaveCount(0)
        ->and($this->hold->refresh()->answer)->toBeNull()
        ->and($later->refresh()->answer)->toBeNull();
});

it('opens the step again and takes the allowance back when the reply cannot be sent', function (Throwable $failure, int $status) {
    $boundWhileSending = null;
    holdRewriteSender($this, function (ThreadMessageInput $input) use ($failure, &$boundWhileSending) {
        $boundWhileSending = $this->hold->fresh()->reply_message_uuid === $input->answerUuid;

        throw $failure;
    });

    holdRewriteAnswer($this, ['answer' => 'allow_similar', 'scope' => 'push'])->assertStatus($status);

    expect($boundWhileSending)->toBeTrue()
        ->and($this->hold->refresh())->answer->toBeNull()->answered_by_user_id->toBeNull()->reply_message_uuid->toBeNull()
        ->and(ThreadAllowance::query()->count())->toBe(0);
})->with([
    'the thread refuses it' => [ThreadActionRefused::because(ThreadActionRefused::TURN_RUNNING, 'Busy.'), 503],
    'it breaks' => [new RuntimeException('down'), 500],
]);

it('does not take the intent of a hold answer from the public message route', function (string $intent) {
    $this->actingAs($this->dana)->postJson(route('threads.messages.store', $this->thread), ['message' => 'Go on', 'intent' => $intent])->assertJsonValidationErrorFor('intent');
})->with(['held_step', 'allowed_list']);

it('asks for the write access of a viewer of a thread with an open hold without calling GitHub', function () {
    $this->withoutVite();
    Queue::fake();
    $sam = User::factory()->create(['github_id' => 777]);
    $this->thread->forceFill(['owner_user_id' => $sam->id, 'created_by_user_id' => $sam->id])->save();

    $this->actingAs($sam)->get(route('threads.show', $this->thread))->assertOk();

    Queue::assertPushed(RefreshRemoteReadJob::class);
});

it('answers 503, opens the step again and allows nothing when the answer goes out under another message', function () {
    Queue::fake();
    YakTask::factory()->create(['thread_id' => $this->thread->id]);
    $this->mock(ThreadTurns::class)->shouldReceive('start')->andReturn((new TaskRun)->forceFill(['prompt_uuid' => (string) Str::uuid()]));

    holdRewriteAnswer($this, ['answer' => 'allow_similar', 'scope' => 'push'])->assertStatus(503);

    expect($this->hold->refresh()->answer)->toBeNull()
        ->and(ThreadAllowance::query()->count())->toBe(0);
});

it('answers 404 to a step of another thread and to a person the policy does not let view the thread', function () {
    // The scoped route binding and the drive middleware refuse both first, so the request is asked on its own too.
    $request = AnswerStepHoldRequest::create('/', 'POST');
    $route = (new Route('POST', '/', []))->bind($request);
    $route->setParameter('thread', $this->thread);
    $route->setParameter('hold', StepHold::factory()->create());
    $request->setRouteResolver(fn () => $route)->setUserResolver(fn () => $this->dana);

    $this->actingAs($this->dana);
    expect(fn () => $request->authorize())->toThrow(NotFoundHttpException::class);

    holdRewriteSender($this);
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'view' ? false : null);
    $this->withoutMiddleware(EnsureThreadDriveRights::class);
    holdRewriteAnswer($this, ['answer' => 'allow_once'])->assertNotFound();

    expect($this->sent)->toHaveCount(0);
});
