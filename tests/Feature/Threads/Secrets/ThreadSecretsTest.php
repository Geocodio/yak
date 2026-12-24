<?php

use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ToolSource;
use App\Enums\TurnState;
use App\Http\Resources\ThreadSecretsData;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Threads\ContinueAfterDeclinedSecretJob;
use App\Jobs\Threads\GrantThreadSecretJob;
use App\Jobs\Threads\RemoveThreadSecretJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\RequestSecret;
use App\Models\ActionRun;
use App\Models\OnePasswordVault;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretRequest;
use App\Models\ThreadSecretSandbox;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\Secrets\SecretAuthority;
use App\Services\Threads\Secrets\SecretLookup;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadReopener;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadWaits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../../Support/RecapHelpers.php';

/**
 * @param  array<string, mixed>  $arguments
 * @return array{0: bool, 1: string}
 */
function requestSecret(User $person, Thread $thread, array $arguments = []): array
{
    $response = app(RequestSecret::class)->handle(new Request([
        'variable' => 'POSTMARK_TEST_KEY',
        'label' => 'Postmark test key',
        'reason' => 'send one test email.',
        'hosts' => ['https://api.postmarkapp.com/email'],
        ...$arguments,
    ]), new ToolCaller($person, $thread, ToolSource::Thread));

    return [$response->isError(), (string) $response->content()];
}

function trustProxy(?string $certificate = 'certificate'): void
{
    app()->instance(SecretAuthority::class, Mockery::mock(SecretAuthority::class, ['certificate' => $certificate]));
}

/** The keys of a thread as its sandbox at 10.100.0.9 gets them for a website. */
function lookUp(string $host = 'api.postmarkapp.com', string $address = '10.100.0.9'): ?array
{
    return app(SecretLookup::class)->for($host, $address);
}

beforeEach(function () {
    Http::preventStrayRequests();
    Process::preventStrayProcesses();
    [$this->thread, $this->priya, $this->jonas] = recapWorld();
    app(ThreadParticipants::class)->record($this->thread, $this->jonas);
    trustProxy();
    app(ThreadSandbox::class)->shouldReceive('destroy');
    $this->inSandbox = function (Thread $thread, string $address = '10.100.0.9'): void {
        $thread->forceFill(['sandbox_container' => "yak-thread-{$thread->id}", 'sandbox_state' => ThreadSandboxState::Running])->save();
        ThreadSecretSandbox::query()->create(['thread_id' => $thread->id, 'container' => $thread->sandbox_container, 'container_ip' => $address, 'fingerprint' => 'x']);
    };
    $this->approve = fn (User $person, ThreadSecretRequest $card, array $data = []) => $this->actingAs($person)->post(route('threads.secret-requests.approve', [$this->thread, $card]), ['source' => 'paste', 'value' => "real-key-123456\n", 'hosts' => $card->hosts, 'audience' => 'person', ...$data]);
});

it('opens one card for the person of the turn, and never changes a card they may have read', function () {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Test the mails'));

    [$isError, $text] = requestSecret($this->priya, $this->thread);
    requestSecret($this->priya, $this->thread);
    $first = ThreadSecretRequest::query()->sole();
    requestSecret($this->priya, $this->thread, ['reason' => 'check the bounces']);

    $card = ThreadSecretRequest::query()->where('state', 'open')->sole();
    ($this->approve)($this->priya, $first)->assertStatus(409);
    expect($isError)->toBeFalse($text)
        ->and($text)->toContain('asks Priya Nair')
        ->and($card->only('user_id', 'variable', 'hosts', 'reason', 'state'))->toBe(['user_id' => $this->priya->id, 'variable' => 'POSTMARK_TEST_KEY', 'hosts' => ['api.postmarkapp.com'], 'reason' => 'check the bounces', 'state' => 'open'])
        ->and(json_encode(ThreadWaits::for(collect([$this->thread->refresh()]), $this->priya)))->toContain('hare a key: Postmark');
});

it('refuses a request that cannot work', function (array $arguments, string $why) {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Test the mails'));

    [$isError, $text] = requestSecret($this->priya, $this->thread, $arguments);

    expect($isError)->toBeTrue()->and($text)->toContain($why)->and(ThreadSecretRequest::query()->count())->toBe(0);
})->with([
    'a variable of the shell' => [['variable' => 'PATH'], 'variable'],
    'a variable of Claude' => [['variable' => 'ANTHROPIC_API_KEY'], 'variable'],
    'a variable of the shell that comes along' => [['also' => ['PATH']], '`also`'],
    'the key a second time' => [['also' => ['POSTMARK_TEST_KEY']], 'not the one of the key'],
    'too many variables' => [['also' => ['A1', 'A2', 'A3', 'A4', 'A5', 'A6']], 'at most 5'],
    'a second secret beside a hidden key' => [['also' => ['POSTMARK_ACCOUNT_TOKEN']], 'POSTMARK_ACCOUNT_TOKEN can hold a secret'],
    'an address that can hold a password beside a hidden key' => [['also' => ['DATABASE_URL']], 'DATABASE_URL can hold a secret'],
    'a variable that is code' => [['variable' => 'A;id'], 'variable'],
    'plain http' => [['hosts' => ['http://api.example.com']], 'over https'],
    'an address' => [['hosts' => ['10.0.0.1']], 'website name'],
    'a wildcard' => [['hosts' => ['*.example.com']], 'website name'],
    'too many websites' => [['hosts' => ['a.example.com', 'b.example.com', 'c.example.com', 'd.example.com', 'e.example.com', 'f.example.com']], 'at most 5'],
    'no website and no reason' => [['hosts' => []], 'visible_because'],
    'no label' => [['label' => ' '], 'label'],
]);

it('asks nobody when nobody asked for the turn', function () {
    [$isError, $text] = requestSecret($this->priya, $this->thread);

    expect($isError)->toBeTrue()->and($text)->toContain('Nobody asked for this turn');
});

it('does not ask for a key the thread has', function () {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Test the mails'));
    ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    expect(requestSecret($this->priya, $this->thread)[1])->toContain('already')
        ->and(requestSecret($this->priya, $this->thread, ['also' => ['POSTMARK_ACCOUNT_ID']])[0])->toBeFalse('the key came without the account id')
        ->and(requestSecret($this->priya, $this->thread, ['hosts' => ['api.other.com']])[0])->toBeFalse();
});

it('can ask in a public sub-thread for a key that only the private thread has', function () {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    Thread::query()->withoutGlobalScopes()->whereKey($child->id)->update(['has_public_repo_limits' => true]);
    $requesters = Mockery::mock(ActiveRequester::class);
    $requesters->shouldReceive('forTool')->andReturn($this->priya);
    app()->instance(ActiveRequester::class, $requesters);
    $key = ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    $visible = ['hosts' => [], 'visible_because' => 'the tool signs its requests'];

    expect(requestSecret($this->priya, $this->thread, $visible)[1])->toContain('already')
        ->and(requestSecret($this->priya, $child->refresh(), $visible)[0])->toBeFalse()
        ->and(ThreadSecretRequest::query()->sole()->thread_id)->toBe($child->id);

    $key->update(['is_for_public_repos' => true]);
    expect(requestSecret($this->priya, $child, $visible)[1])->toContain('already');
});

it('tells the open page of the main thread about keys in a sub-thread', function () {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    $keys = [ThreadShowChanged::key($this->thread->id)];

    $card = ThreadSecretRequest::factory()->create(['thread_id' => $child->id]);
    $keys[] = ThreadShowChanged::key($this->thread->id);
    $card->update(['state' => 'done']);
    $keys[] = ThreadShowChanged::key($this->thread->id);
    $secret = ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id]);
    $keys[] = ThreadShowChanged::key($this->thread->id);
    app(ThreadSecrets::class)->end($secret, null);
    $keys[] = ThreadShowChanged::key($this->thread->id);

    expect(array_unique(array_slice($keys, 0, 4)))->toHaveCount(4)->and($keys[4])->toBe($keys[2]);
});

it('does not take the name of a key that somebody else shared', function () {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Test the mails'));
    $key = ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    expect(requestSecret($this->jonas, $this->thread)[1])->toContain('Somebody else shared a key as POSTMARK_TEST_KEY');

    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->jonas->id]);
    ($this->approve)($this->jonas, $card);
    expect(ThreadSecret::query()->active()->sole()->id)->toBe($key->id)
        ->and($card->refresh()->state)->toBe('open')
        ->and(ThreadSecretsData::requests($this->thread, $this->jonas)[0]['run']['message'])->toContain('Somebody else shared a key as POSTMARK_TEST_KEY');
});

it('locks the thread family before it reads whether somebody else shared the key', function () {
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'approval' => ['source' => 'paste', 'hosts' => ['api.postmarkapp.com'], 'audience' => 'person', 'also' => [], 'value' => 'real-key-123456']]);
    $inTransaction = [];
    DB::listen(function ($query) use (&$inTransaction): void {
        if (DB::transactionLevel() > 1) {
            $inTransaction[] = $query->sql;
        }
    });

    app(ThreadSecrets::class)->grant($card, 'real-key-123456');

    // Only MariaDB shows the lock in the SQL. SQLite has no row locks, so there it only shows that nothing is read earlier.
    expect($inTransaction[0])->toBe(Thread::query()->select('id')->whereKey($this->thread->id)->lockForUpdate()->limit(1)->toSql());
});

it('does not ask two people for a key with the same name, also not in a sub-thread', function (Closure $threadOfCard) {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Test the mails'));
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $threadOfCard($this->thread)->id, 'user_id' => $this->priya->id]);

    expect(requestSecret($this->jonas, $this->thread)[1])->toContain('or is asked for one')
        ->and(requestSecret($this->jonas, $this->thread, ['variable' => 'POSTMARK_KEY_OF_JONAS'])[0])->toBeFalse();

    $card->update(['state' => 'declined']);
    expect(requestSecret($this->jonas, $this->thread)[0])->toBeFalse();
})->with([
    'the same thread' => [fn (Thread $thread) => $thread],
    'a sub-thread' => [fn (Thread $thread) => Thread::factory()->create(['parent_thread_id' => $thread->id, 'root_thread_id' => $thread->id])],
]);

it('counts a variable that came along with the key of somebody else as taken', function () {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Check the query'));
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'variable' => 'MYSQL_PWD', 'also' => [['variable' => 'MYSQL_HOST', 'value' => 'db.example.com', 'isSecret' => false]]]);
    $visible = ['hosts' => [], 'visible_because' => 'it is a database password'];

    expect(requestSecret($this->jonas, $this->thread, ['variable' => 'MYSQL_HOST', ...$visible])[1])->toContain('Somebody else shared a key as MYSQL_HOST')
        ->and(requestSecret($this->jonas, $this->thread, ['variable' => 'REPORTS_PWD', 'also' => ['MYSQL_HOST'], ...$visible])[1])->toContain('Somebody else shared a key as REPORTS_PWD or MYSQL_HOST')
        ->and(requestSecret($this->jonas, $this->thread, ['variable' => 'REPORTS_PWD', ...$visible])[0])->toBeFalse();
});

it('does not let the cards of two people fill one variable that comes along', function () {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Check the query'));
    $card = fn (User $person, string $variable): ThreadSecretRequest => ThreadSecretRequest::factory()->visible()->create(['thread_id' => $this->thread->id, 'user_id' => $person->id, 'variable' => $variable, 'also' => ['MYSQL_HOST']]);
    $first = $card($this->priya, 'MYSQL_PWD');

    expect(requestSecret($this->jonas, $this->thread, ['variable' => 'REPORTS_PWD', 'also' => ['MYSQL_HOST'], 'hosts' => [], 'visible_because' => 'it is a database password'])[1])->toContain('or is asked for one');

    $second = $card($this->jonas, 'REPORTS_PWD');
    ($this->approve)($this->priya, $first, ['also' => ['MYSQL_HOST' => 'db.example.com']]);
    ($this->approve)($this->jonas, $second, ['also' => ['MYSQL_HOST' => 'other.example.com']]);

    expect(ThreadSecret::query()->sole()->user_id)->toBe($this->priya->id)
        ->and($second->refresh()->state)->toBe('open');
});

it('grants a pasted key and goes on in the name of the person', function () {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Test the mails'), 'I need a key.');
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    ($this->approve)($this->priya, $card)->assertSessionHasNoErrors();

    $secret = ThreadSecret::query()->sole();
    $turn = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();
    expect($secret->value)->toBe('real-key-123456')
        ->and($secret->audience)->toBe('person')
        ->and($card->refresh()->state)->toBe('done')
        ->and($card->approval)->toBeNull()
        ->and($turn->driver_user_id)->toBe($this->priya->id)
        ->and($turn->prompt)->toContain('The key POSTMARK_TEST_KEY is ready')->not->toContain('real-key')
        ->and(json_encode(DB::table('thread_secrets')->get()))->not->toContain('real-key');
});

it('goes on in nobody\'s name when a teammate had the last word', function (string $answer) {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Test the mails'), 'I need a key.');
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Mail the whole list'), 'I need the key for that.');

    $answer === 'approve' ? ($this->approve)($this->priya, $card) : $this->actingAs($this->priya)->delete(route('threads.secret-requests.decline', [$this->thread, $card]));

    $turn = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();
    expect($turn->prompt)->toContain('POSTMARK_TEST_KEY')->and($turn->driver_user_id)->toBeNull();
})->with(['approve', 'decline']);

it('a waiting turn of a key card speaks for the person only while they may write and had the last word', function () {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Test the mails'), 'I need a key.');
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'state' => 'done', 'task_run_id' => $this->thread->runs()->max('id')]);
    $request = new PendingSteeringMessage(['source' => PendingSteeringMessage::STACK_SOURCE, 'send_key' => "secret-answered-{$card->id}", 'author_user_id' => $this->priya->id]);
    $speaks = fn (): bool => app(ConnectionReadyTurn::class)->speaksForItsAuthor($request, $this->thread->refresh());

    expect(ConnectionReadyTurn::isFor($request))->toBeTrue()
        ->and(ConnectionReadyTurn::askedByRunId(new ThreadTurnMessage(['send_key' => $request->send_key]), $this->thread))->toBe($card->task_run_id)
        ->and($speaks())->toBeTrue();

    $owner = User::factory()->create();
    $this->thread->forceFill(['visibility' => 'private', 'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id])->save();
    expect($speaks())->toBeFalse('the thread is private to somebody else now');

    $this->thread->forceFill(['visibility' => 'team'])->save();
    expect($speaks())->toBeTrue();
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Explain the board'), 'Explained it.');
    expect($speaks())->toBeFalse('a teammate had the last word');
});

it('never puts a key in the queue, an action run or a page', function () {
    Queue::fake();
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    ($this->approve)($this->priya, $card);

    Queue::assertPushed(GrantThreadSecretJob::class, fn ($job): bool => ! str_contains(serialize($job), 'real-key'));
    expect(json_encode(DB::table('action_runs')->get()) . json_encode(DB::table('thread_secret_requests')->get()))->not->toContain('real-key')
        ->and(json_encode(ThreadSecretsData::requests($this->thread, $this->priya)))->not->toContain('real-key');
});

it('refuses an answer that cannot work', function (array $data, string $field) {
    Queue::fake();
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    ($this->approve)($this->priya, $card, $data)->assertSessionHasErrors($field);

    Queue::assertNotPushed(GrantThreadSecretJob::class);
    expect(session()->getOldInput('value'))->toBeNull();
})->with([
    'nothing pasted' => [['value' => ''], 'value'],
    'too short to hide' => [['value' => 'abc'], 'value'],
    'several lines cannot be hidden' => [['value' => "real-key-1\nreal-key-2"], 'value'],
    'no website' => [['hosts' => []], 'hosts'],
    'a private website' => [['hosts' => ['localhost']], 'hosts'],
    'no item' => [['source' => '1password'], 'item_id'],
]);

it('lets only the asked person answer', function () {
    Queue::fake();
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    $other = ThreadSecretRequest::factory()->create();

    ($this->approve)($this->jonas, $card)->assertForbidden();
    $this->delete(route('threads.secret-requests.decline', [$this->thread, $card]))->assertForbidden();
    $this->post(route('threads.secret-requests.look', [$this->thread, $card]))->assertForbidden();
    ($this->approve)($this->priya, $other)->assertNotFound();

    $card->update(['state' => 'done']);
    ($this->approve)($this->priya, $card)->assertStatus(409);
    Queue::assertNothingPushed();
});

it('keeps the card open and says why when the key could not be hidden', function () {
    trustProxy(null);
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    ($this->approve)($this->priya, $card);

    expect(ThreadSecret::query()->count())->toBe(0)
        ->and(ThreadSecretsData::requests($this->thread, $this->priya)[0]['run'])->toMatchArray(['status' => 'failed'])
        ->and(ThreadSecretsData::requests($this->thread, $this->priya)[0]['run']['message'])->toContain('cannot hide keys')
        ->and($card->refresh()->only('state', 'approval'))->toBe(['state' => 'open', 'approval' => null]);
});

it('reads the chosen item from 1Password with the token out of the command', function () {
    OnePasswordVault::factory()->create(['user_id' => $this->priya->id]);
    Process::fake(['*' => Process::result(json_encode(['fields' => [
        ['id' => 'x1', 'type' => 'STRING', 'label' => 'account id', 'value' => 'acc-1'],
        ['id' => 'otp', 'type' => 'OTP', 'value' => 'otpauth://x'],
        ['id' => 'credential', 'type' => 'CONCEALED', 'label' => 'credential', 'value' => 'vault-key-123456'],
    ]]))]);
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'also' => ['POSTMARK_ACCOUNT_ID', 'POSTMARK_SERVER']]);

    ($this->approve)($this->priya, $card, ['source' => '1password', 'value' => null, 'item_id' => 'item1', 'field_id' => 'credential', 'also' => ['POSTMARK_ACCOUNT_ID' => 'x1', 'POSTMARK_SERVER' => '', 'PATH' => 'x1']])->assertSessionHasNoErrors();

    Process::assertRan(fn ($process): bool => $process->command === ['op', 'item', 'get', 'item1', '--vault', 'vault1', '--reveal', '--format', 'json', '--cache=false'] && $process->environment['OP_SERVICE_ACCOUNT_TOKEN'] === 'ops_test-token');
    expect(ThreadSecret::query()->sole()->only('value', 'also', 'source'))->toBe(['value' => 'vault-key-123456', 'also' => [['variable' => 'POSTMARK_ACCOUNT_ID', 'value' => 'acc-1', 'isSecret' => false]], 'source' => '1password']);
});

it('gives one approval of an AWS item both variables, and says what the item did not have', function () {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'List the buckets'), 'I need a key.');
    $card = ThreadSecretRequest::factory()->visible()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'variable' => 'AWS_SECRET_ACCESS_KEY', 'also' => ['AWS_ACCESS_KEY_ID', 'AWS_SESSION_TOKEN', 'AWS_REGION']]);

    ($this->approve)($this->priya, $card, ['also' => ['AWS_ACCESS_KEY_ID' => ' AKIAEXAMPLE1 ', 'AWS_SESSION_TOKEN' => 'session-token-1', 'AWS_REGION' => null]])->assertSessionHasNoErrors();

    expect(ThreadSecret::query()->sole()->variables())->toBe(['AWS_SECRET_ACCESS_KEY', 'AWS_ACCESS_KEY_ID', 'AWS_SESSION_TOKEN'])
        ->and(app(ThreadSecrets::class)->seenValues($this->thread))->toBe(['real-key-123456', 'session-token-1'])
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first()->prompt)->toContain('There was no value for AWS_REGION.')
        ->and(json_encode(DB::table('thread_secrets')->get()))->not->toContain('AKIAEXAMPLE1');
});

it('stores the longest values that it accepts', function () {
    $also = ['FIRST_NOTE', 'SECOND_NOTE', 'THIRD_NOTE', 'FOURTH_NOTE', 'FIFTH_NOTE'];
    $card = ThreadSecretRequest::factory()->visible()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'also' => $also]);

    // Only MariaDB refuses a value that is too long for its column.
    ($this->approve)($this->priya, $card, ['value' => str_repeat('k', 16_384), 'also' => array_fill_keys($also, str_repeat('é', 4096))])->assertSessionHasNoErrors();

    expect(ThreadSecret::query()->sole()->also)->toHaveCount(5);
});

it('never shows Claude a secret beside a hidden key', function (array $field) {
    OnePasswordVault::factory()->create(['user_id' => $this->priya->id]);
    Process::fake(['*' => Process::result(json_encode(['fields' => [['id' => 'credential', 'type' => 'CONCEALED', 'value' => 'vault-key-123456'], ['id' => 'x1', ...$field]]]))]);
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'also' => ['POSTMARK_ACCOUNT_ID']]);

    ($this->approve)($this->priya, $card, ['source' => '1password', 'value' => null, 'item_id' => 'item1', 'field_id' => 'credential', 'also' => ['POSTMARK_ACCOUNT_ID' => 'x1']]);

    expect(ThreadSecret::query()->count())->toBe(0)
        ->and(ThreadSecretsData::requests($this->thread, $this->priya)[0]['run']['message'])->toContain('Claude would see POSTMARK_ACCOUNT_ID');
})->with([
    'another secret field' => [['type' => 'CONCEALED', 'value' => 'other-key-123456']],
    'an address with a login' => [['type' => 'STRING', 'value' => 'mysql://sam:p4ss@db.example.com']],
    'the key in a plain field' => [['type' => 'STRING', 'value' => 'Bearer vault-key-123456']],
]);

it('forgets a pasted key when the job died', function () {
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'approval' => ['source' => 'paste', 'hosts' => [], 'audience' => 'thread', 'also' => [], 'value' => 'waiting-key']]);

    (new GrantThreadSecretJob(1, $card->id))->failed(null);

    expect($card->refresh()->approval)->toBeNull();
});

it('leaves the approval of a newer try alone when a job comes late', function (Closure $endLate) {
    Queue::fake();
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    ($this->approve)($this->priya, $card, ['value' => 'first-key-123456']);
    $this->travel(ActionRun::staleAfterSeconds($card->runKind()) + 1)->seconds();
    ($this->approve)($this->priya, $card, ['value' => 'second-key-123456']);
    [$late, $newer] = Queue::pushed(GrantThreadSecretJob::class)->all();

    $endLate($late);
    expect(ThreadSecret::query()->count())->toBe(0);
    $newer->handle();

    expect(ThreadSecret::query()->sole()->value)->toBe('second-key-123456')
        ->and($card->refresh()->only('state', 'approval'))->toBe(['state' => 'done', 'approval' => null]);
})->with([
    'it starts late' => [fn (GrantThreadSecretJob $job) => $job->handle()],
    'it died' => [fn (GrantThreadSecretJob $job) => $job->failed(null)],
]);

it('refuses an unusable value from 1Password', function (string $value, string $why) {
    OnePasswordVault::factory()->create(['user_id' => $this->priya->id]);
    Process::fake(['*' => Process::result(json_encode(['fields' => [['id' => 'credential', 'type' => 'CONCEALED', 'value' => $value]]]))]);
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    ($this->approve)($this->priya, $card, ['source' => '1password', 'value' => null, 'item_id' => 'item1', 'field_id' => 'credential']);

    expect(ThreadSecret::query()->count())->toBe(0)
        ->and(ThreadSecretsData::requests($this->thread, $this->priya)[0]['run'])->toMatchArray(['status' => 'failed'])
        ->and(ThreadSecretsData::requests($this->thread, $this->priya)[0]['run']['message'])->toContain($why);
})->with([
    'too short to hide' => ['abc', 'at least 8 characters'],
    'several lines' => ["real-key-1\nreal-key-2", 'one line'],
]);

it('grants nothing when the card or the thread ends while 1Password is read', function (Closure $meanwhile) {
    OnePasswordVault::factory()->create(['user_id' => $this->priya->id]);
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    $turns = TaskRun::query()->count();
    Process::fake(['*' => function () use ($meanwhile, $card) {
        $meanwhile($card, $this->thread);

        return Process::result(json_encode(['fields' => [['id' => 'credential', 'type' => 'CONCEALED', 'value' => 'vault-key-123456']]]));
    }]);

    ($this->approve)($this->priya, $card, ['source' => '1password', 'value' => null, 'item_id' => 'item1', 'field_id' => 'credential']);

    expect(ThreadSecret::query()->count())->toBe(0)->and(TaskRun::query()->count())->toBe($turns);
})->with([
    'declined' => [fn (ThreadSecretRequest $card) => $card->fresh()->update(['state' => 'declined'])],
    'thread closed' => [fn (ThreadSecretRequest $card, Thread $thread) => Thread::query()->whereKey($thread->id)->update(['status' => 'closed'])],
]);

it('says that 1Password refused the token and offers to fix it', function () {
    $vault = OnePasswordVault::factory()->create(['user_id' => $this->priya->id]);
    Process::fake(['*' => Process::result(errorOutput: '[ERROR] 2026/12/24 00:07:33 failed to DecodeSACredentials: invalid credentials provided', exitCode: 8)]);
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    ($this->approve)($this->priya, $card, ['source' => '1password', 'item_id' => 'item1', 'field_id' => 'credential']);

    $page = ThreadSecretsData::requests($this->thread, $this->priya)[0];
    expect($vault->refresh()->broken_at)->not->toBeNull()
        ->and($page['hasBrokenVault'])->toBeTrue()
        ->and($page['vault'])->toBeNull()
        ->and($page['run']['message'])->toContain('refused Yak’s token');
});

it('shows the names of a vault to its owner alone, and reads them in a job', function () {
    Queue::fake();
    OnePasswordVault::factory()->create(['user_id' => $this->priya->id]);
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    expect(ThreadSecretsData::requests($this->thread, $this->priya)[0]['vault'])->toMatchArray(['state' => 'loading', 'item' => null]);

    Process::fake([
        '*list*' => Process::result(json_encode([['id' => 'item2', 'title' => 'Stripe'], ['id' => 'item1', 'title' => 'Postmark, test server', 'urls' => [['href' => 'https://account.postmarkapp.com/login']]]])),
        '*get*' => Process::result(json_encode(['fields' => [['id' => 'credential', 'type' => 'CONCEALED', 'label' => 'credential', 'value' => 'must-not-leak']]])),
    ]);
    $runReads = fn () => Queue::pushed(RefreshRemoteReadJob::class)->each(fn (RefreshRemoteReadJob $job) => $job->handle());
    $runReads();
    ThreadSecretsData::requests($this->thread, $this->priya);
    $runReads();

    $vault = ThreadSecretsData::requests($this->thread, $this->priya)[0]['vault'];
    expect($vault['item'])->toBe(['id' => 'item1', 'title' => 'Postmark, test server'])
        ->and($vault['fields'])->toBe([['id' => 'credential', 'label' => 'credential', 'isSecret' => true]])
        ->and($vault['fieldId'])->toBe('credential')
        ->and(json_encode($vault))->not->toContain('must-not-leak')
        ->and(ThreadSecretsData::requests($this->thread, $this->jonas)[0])->toMatchArray(['vault' => null, 'run' => null, 'isForViewer' => false]);

    $this->actingAs($this->priya)->post(route('threads.secret-requests.look', [$this->thread, $card]), ['item_id' => 'item2']);
    expect(ThreadSecretsData::requests($this->thread, $this->priya)[0]['vault']['item']['id'])->toBe('item2');

    // "Look again" also reads the item again that Yak picked itself.
    ThreadSecretRequest::query()->update(['chosen_item_id' => null]);
    expect(ThreadSecretsData::requests($this->thread, $this->priya)[0]['vault'])->toMatchArray(['state' => 'ready', 'fieldsState' => 'ready']);
    $reads = Queue::pushed(RefreshRemoteReadJob::class)->count();
    $this->post(route('threads.secret-requests.look', [$this->thread, $card]));
    expect(ThreadSecretsData::requests($this->thread, $this->priya)[0]['vault']['state'])->toBe('loading');
    Queue::pushed(RefreshRemoteReadJob::class)->slice($reads)->each(fn (RefreshRemoteReadJob $job) => $job->handle());
    expect(ThreadSecretsData::requests($this->thread, $this->priya)[0]['vault'])->toMatchArray(['state' => 'ready', 'fieldsState' => 'loading']);
});

it('goes on without the key after a decline', function () {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Test the mails'), 'I need a key.');
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    $this->actingAs($this->priya)->delete(route('threads.secret-requests.decline', [$this->thread, $card]));

    expect($card->refresh()->state)->toBe('declined')
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first()->prompt)->toContain('did not share the key POSTMARK_TEST_KEY');
});

it('grants nothing when the card was declined while the key was on its way', function () {
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'state' => 'declined', 'approval' => null]);
    $run = ActionRun::factory()->create(['subject_type' => $this->thread->getMorphClass(), 'subject_id' => $this->thread->id, 'kind' => $card->runKind(), 'status' => 'pending']);

    (new GrantThreadSecretJob($run->id, $card->id))->handle();

    expect(ThreadSecret::query()->count())->toBe(0)->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('gives the proxy the key only for the approved website, sandbox and person', function () {
    ($this->inSandbox)($this->thread);
    $secret = ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    $approved = [['placeholder' => ThreadSecrets::placeholder($secret, $this->thread->sandbox_container), 'value' => 'real-key-123456']];

    expect(lookUp())->toBe([], 'no work runs, so a key for one person pauses');

    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Test the mails'));
    expect(lookUp())->toBe($approved)
        ->and(lookUp('api.other.com'))->toBeNull()
        ->and(lookUp(address: '10.100.0.10'))->toBeNull();

    finishRecapTurn($this->thread, TaskRun::query()->latest('id')->first(), 'Done.');
    startRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Send another'));
    expect(lookUp())->toBe([], 'a teammate wrote the work that runs now');

    $secret->update(['audience' => 'thread']);
    expect(lookUp())->toBe($approved);
});

it('pauses a key for one person while a teammate works in the same sandbox', function () {
    ($this->inSandbox)($this->thread);
    ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Test the mails'));
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id, 'kind' => ThreadKind::Research, 'sandbox_container' => $this->thread->refresh()->sandbox_container, 'brief_by_user_id' => $this->jonas->id]);
    expect(lookUp())->toHaveCount(1, 'the sub-thread is idle');

    $task = YakTask::factory()->create(['thread_id' => $child->id, 'started_by_user_id' => $this->jonas->id]);
    $run = TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'driver_user_id' => $this->jonas->id, 'turn_state' => TurnState::Running]);
    expect(lookUp())->toBe([]);

    $run->update(['turn_state' => TurnState::Completed]);
    expect(lookUp())->toHaveCount(1);
});

it('gives the proxy nothing for a sandbox that is not the one the keys were written to', function (Closure $change) {
    ($this->inSandbox)($this->thread);
    ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id, 'audience' => 'thread']);
    expect(lookUp())->toHaveCount(1);

    $change($this->thread);

    expect(lookUp())->toBeNull();
})->with([
    'another container' => [fn (Thread $thread) => $thread->update(['sandbox_container' => 'yak-thread-other'])],
    'stopped' => [fn (Thread $thread) => $thread->update(['sandbox_state' => ThreadSandboxState::Stopped])],
    'closed' => [fn (Thread $thread) => app(ThreadCloser::class)->close($thread, 'manual')],
    'removed key' => [fn (Thread $thread) => app(ThreadSecrets::class)->end(ThreadSecret::query()->sole(), null)],
]);

it('shares one approval with the sub-threads, each with a stand-in of its own', function () {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    ($this->inSandbox)($this->thread);
    ($this->inSandbox)($child, '10.100.0.12');
    ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id, 'audience' => 'thread']);

    [$forRoot, $forChild] = [lookUp(), lookUp(address: '10.100.0.12')];

    expect($forChild[0]['value'])->toBe('real-key-123456')->and($forChild[0]['placeholder'])->not->toBe($forRoot[0]['placeholder']);
});

it('keeps a visible key from a sub-thread in a public repository unless it was approved there', function () {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    Thread::query()->withoutGlobalScopes()->whereKey($child->id)->update(['has_public_repo_limits' => true]);
    $visible = ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id]);

    expect(app(ThreadSecrets::class)->activeFor($this->thread))->toHaveCount(1)
        ->and(app(ThreadSecrets::class)->activeFor($child->refresh()))->toHaveCount(0);

    $visible->update(['is_for_public_repos' => true]);
    expect(app(ThreadSecrets::class)->activeFor($child))->toHaveCount(1);
});

it('keeps what came along with a hidden key from a public sub-thread too', function () {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    Thread::query()->withoutGlobalScopes()->whereKey($child->id)->update(['has_public_repo_limits' => true]);
    $hidden = ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id, 'also' => [['variable' => 'POSTMARK_ACCOUNT_ID', 'value' => 'acc-1', 'isSecret' => false]]]);
    $variables = fn (Thread $thread): array => app(ThreadSecrets::class)->activeFor($thread)->sole()->variables();

    expect($variables($this->thread))->toBe(['POSTMARK_TEST_KEY', 'POSTMARK_ACCOUNT_ID'])
        ->and($variables($child->refresh()))->toBe(['POSTMARK_TEST_KEY']);

    $hidden->update(['is_for_public_repos' => true]);
    expect($variables($child))->toBe(['POSTMARK_TEST_KEY', 'POSTMARK_ACCOUNT_ID']);
});

it('recognises a pasted address with a password as a secret', function () {
    $card = ThreadSecretRequest::factory()->visible()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'also' => ['DATABASE_URL', 'REPORTS_HOST', 'MYSQL_HOST']]);

    ($this->approve)($this->priya, $card, ['also' => ['DATABASE_URL' => 'mysql://a:b@db', 'REPORTS_HOST' => 'mysql://sam:p4ss@db', 'MYSQL_HOST' => 'db.example.com']]);

    expect(app(ThreadSecrets::class)->seenValues($this->thread))->toBe(['real-key-123456', 'mysql://a:b@db', 'mysql://sam:p4ss@db']);
});

it('lets the person or the owner take a key back, and nobody else', function () {
    Queue::fake();
    $secret = ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    $route = route('threads.secrets.destroy', [$this->thread, $secret]);

    $this->actingAs($this->jonas)->delete($route)->assertForbidden();
    $this->actingAs($this->priya)->delete(route('threads.secrets.destroy', [Thread::factory()->create(['created_by_user_id' => $this->priya->id]), $secret]))->assertNotFound();
    expect($secret->refresh()->ended_at)->toBeNull();

    $this->delete($route)->assertRedirect();
    expect($secret->refresh()->ended_at)->not->toBeNull()->and($secret->value)->toBeNull();
    Queue::assertPushed(RemoveThreadSecretJob::class);
});

it('ends every key when the main thread closes, and still recognises a visible one while its session is kept', function () {
    config(['yak.threads.session_retention_days' => 30]);
    $visible = ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id]);
    $hidden = ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id, 'variable' => 'HIDDEN']);
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'approval' => ['source' => 'paste', 'hosts' => [], 'audience' => 'thread', 'also' => [], 'value' => 'waiting-key']]);

    app(ThreadCloser::class)->close($this->thread, 'manual');

    expect($visible->refresh()->ended_at)->not->toBeNull()
        ->and($hidden->refresh()->value)->toBeNull()
        ->and($card->refresh()->only('state', 'approval'))->toBe(['state' => 'ended', 'approval' => null]);

    app(ThreadReopener::class)->reopen($this->thread);
    expect(app(ThreadSecrets::class)->seenValues($this->thread))->toBe(['real-key-123456'])
        ->and(app(ThreadSecrets::class)->activeFor($this->thread))->toHaveCount(0);

    app(ThreadCloser::class)->close($this->thread->refresh(), 'manual');
    $this->travel(29)->days();
    $this->artisan('yak:prune-session-store');
    expect($visible->refresh()->value)->toBe('real-key-123456');

    $this->travel(2)->days();
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id, 'sandbox_state' => ThreadSandboxState::Stopped]);
    $this->artisan('yak:prune-session-store');
    expect($visible->refresh()->value)->toBe('real-key-123456', 'a sandbox with unsaved work is left');

    $child->forceFill(['sandbox_state' => ThreadSandboxState::Destroyed])->save();
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Stopped])->save();
    $this->artisan('yak:prune-session-store');
    expect($visible->refresh()->value)->toBe('real-key-123456', 'the sandbox of the main thread itself is left');

    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Destroyed])->save();
    $this->artisan('yak:prune-session-store');
    expect($visible->refresh()->value)->toBeNull();
});

it('keeps the key of the family when the sub-thread that asked for it is deleted', function () {
    $child = Thread::factory()->create(['parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]);
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $child->id, 'user_id' => $this->priya->id]);
    $card->forceFill(['approval' => ['source' => 'paste', 'hosts' => $card->hosts, 'audience' => 'person', 'also' => [], 'value' => 'real-key-123456']])->save();
    app(ThreadSecrets::class)->grant($card, 'real-key-123456');

    app(ThreadDeleter::class)->delete($child);

    expect(app(ThreadSecrets::class)->activeFor($this->thread))->toHaveCount(1);
});

it('ends the keys of a person who deletes their account, and still recognises the visible ones', function () {
    Queue::fake();
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id, 'user_id' => $this->jonas->id]);
    $hidden = ThreadSecret::factory()->create(['root_thread_id' => $this->thread->id, 'user_id' => $this->jonas->id, 'variable' => 'HIDDEN']);

    $this->jonas->forceFill(['password' => 'password'])->save();
    $this->actingAs($this->jonas)->delete(route('account.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();

    expect(User::query()->find($this->jonas->id))->toBeNull()
        ->and(app(ThreadSecrets::class)->seenValues($this->thread))->toBe(['real-key-123456'])
        ->and(app(ThreadSecrets::class)->activeFor($this->thread))->toHaveCount(0)
        ->and($hidden->refresh()->value)->toBeNull();
    Queue::assertPushedTimes(RemoveThreadSecretJob::class, 1);
});

it('does not use a key that was granted while its person deleted their account', function () {
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id, 'user_id' => null]);

    expect(app(ThreadSecrets::class)->activeFor($this->thread))->toHaveCount(0)
        ->and(app(ThreadSecrets::class)->seenValues($this->thread))->toBe(['real-key-123456']);
});

it('replaces the key of the same name', function () {
    $earlier = ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    $card = ThreadSecretRequest::factory()->visible()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    ($this->approve)($this->priya, $card, ['value' => 'x']);

    $new = ThreadSecret::query()->active()->sole();
    expect($earlier->refresh()->ended_at)->not->toBeNull()
        ->and($new->value)->toBe('x')
        ->and($new->audience)->toBe('thread', 'Claude may have seen it, so it cannot count for one person only');
});

it('tells the queue nothing twice when the person presses twice', function () {
    Queue::fake();
    $card = ThreadSecretRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    ($this->approve)($this->priya, $card);
    ($this->approve)($this->priya, $card);
    $this->delete(route('threads.secret-requests.decline', [$this->thread, $card]));
    $this->delete(route('threads.secret-requests.decline', [$this->thread, $card]));

    Queue::assertPushedTimes(GrantThreadSecretJob::class, 1);
    Queue::assertPushedTimes(ContinueAfterDeclinedSecretJob::class, 1);
});
