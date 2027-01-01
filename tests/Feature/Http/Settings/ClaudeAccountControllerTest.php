<?php

use App\DataTransferObjects\AccountValidation;
use App\Enums\ClaudeAccountStatus;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\TurnState;
use App\Jobs\Settings\DeleteClaudeAccountJob;
use App\Jobs\Settings\ValidateClaudeAccountJob;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeAccountValidator;
use App\Services\Threads\ThreadCommands;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

const HTTP_NEW_CLAUDE_SECRET = 'sk-ant-oat01-brandnewsecretvalue000000000000';

function answerClaudeKeyCheck(bool $valid = true, ?string $error = null): void
{
    $validator = Mockery::mock(ClaudeAccountValidator::class);
    $validator->shouldReceive('validate')->andReturn(new AccountValidation($valid, $error));
    app()->instance(ClaudeAccountValidator::class, $validator);
}

/** @return array<string, mixed> */
function newClaudeAccountForm(array $overrides = []): array
{
    return ['name' => 'Work', 'kind' => 'setup_token', 'secret' => HTTP_NEW_CLAUDE_SECRET, 'default_model' => 'sonnet', ...$overrides];
}

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    answerClaudeKeyCheck();
    // A passed check refreshes the model catalog; an empty list keeps the built-in one.
    Http::fake(['*/v1/models*' => Http::response(['data' => []])]);
});

it('saves the account as checking and leaves the key check to an encrypted job', function () {
    Queue::fake();
    Process::fake();

    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm(['secret' => " sk-ant-oat01-brandnew\n secretvalue000000000000 "]))
        ->assertRedirect(route('settings.claude-accounts'))
        ->assertSessionHas('success', 'Account added. Yak is checking the key.');

    Process::assertNothingRan();
    Http::assertNothingSent();
    $account = ClaudeAccount::query()->sole();
    expect($account->status)->toBe(ClaudeAccountStatus::Checking)
        ->and($account->validated_at)->toBeNull()
        ->and($account->owner_user_id)->toBe($this->user->id)
        ->and($account->secret)->toBe(HTTP_NEW_CLAUDE_SECRET)
        ->and(DB::table('claude_accounts')->value('secret'))->not->toContain(HTTP_NEW_CLAUDE_SECRET)
        ->and($account->expires_at->toDateTimeString())->toBe(now()->addYear()->toDateTimeString())
        ->and($account->is_default)->toBeFalse()
        ->and(session('claudeAccountRunKind'))->toBe("claude-account.validate:{$account->id}");
    Queue::assertPushed(ValidateClaudeAccountJob::class, fn (ValidateClaudeAccountJob $job) => $job instanceof ShouldBeEncrypted && $job->accountId === $account->id && $job->makeDefault === false);
    $this->get(route('settings.claude-accounts'))->assertInertia(fn (Assert $page) => $page
        ->has('userActionRuns', 1)
        ->loadDeferredProps('accounts', fn (Assert $reload) => $reload->has('accounts', 1)->where('accounts.0.id', $account->id)->where('accounts.0.status', 'checking')));
});

it('activates a checked account, makes only the first one the default and never shows the secret', function () {
    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm())->assertRedirect();
    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm(['name' => 'Second', 'secret' => 'sk-ant-api03-apikeyvalue', 'icon' => 'briefcase', 'color' => 'violet', 'default_effort' => 'high']))->assertSessionHasNoErrors();

    [$first, $second] = ClaudeAccount::query()->orderBy('id')->get()->all();
    expect($first->status)->toBe(ClaudeAccountStatus::Active)
        ->and($first->validated_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($first->is_default)->toBeTrue()
        ->and($second->is_default)->toBeFalse()
        ->and($second->kind->value)->toBe('api_key')
        ->and($second->expires_at)->toBeNull()
        ->and($second->default_effort)->toBe('high');

    $body = $this->get(route('settings.claude-accounts'))->getContent();
    expect($body)->not->toContain(HTTP_NEW_CLAUDE_SECRET)->and(json_encode(session()->all()))->not->toContain(HTTP_NEW_CLAUDE_SECRET);

    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm(['name' => 'Third', 'make_default' => true, 'expires_at' => now()->addDay()->toDateString()]));
    $third = ClaudeAccount::query()->where('name', 'Third')->sole();
    expect($third->is_default)->toBeTrue()
        ->and($first->fresh()->is_default)->toBeFalse()
        ->and($third->expires_at->toDateString())->toBe(now()->addDay()->toDateString());
});

it('keeps an account that fails its check listed as invalid and hides the secret in the reason', function () {
    answerClaudeKeyCheck(false, 'Rejected ' . HTTP_NEW_CLAUDE_SECRET);

    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm())->assertRedirect(route('settings.claude-accounts'));

    $account = ClaudeAccount::query()->sole();
    $run = ActionRun::query()->where('kind', "claude-account.validate:{$account->id}")->sole();
    expect($account->status)->toBe(ClaudeAccountStatus::Invalid)
        ->and($account->validated_at)->toBeNull()
        ->and($account->is_default)->toBeFalse()
        ->and($account->last_error)->toBe('Rejected [hidden]')
        ->and($run->status)->toBe('failed')
        ->and($run->message)->toBe('Rejected [hidden]')
        ->and(json_encode([$run->toArray(), session()->all()]))->not->toContain(HTTP_NEW_CLAUDE_SECRET);
});

it('refuses a new account with a bad field', function (string $field, array $form) {
    ClaudeAccount::factory()->for($this->user, 'owner')->create(['name' => 'Taken']);

    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm($form))->assertSessionHasErrors($field);

    expect(ClaudeAccount::query()->count())->toBe(1);
})->with([
    'no name' => ['name', ['name' => '']],
    'name of 61 characters' => ['name', ['name' => str_repeat('a', 61)]],
    'name used by the same owner' => ['name', ['name' => 'Taken']],
    'no secret' => ['secret', ['secret' => '']],
    'secret that is no Claude key' => ['secret', ['secret' => 'claude-token-1234']],
    'secret of 2001 characters' => ['secret', ['secret' => 'sk-ant-oat01-' . str_repeat('a', 1988)]],
    'unknown model' => ['default_model', ['default_model' => 'gpt']],
    'unknown effort' => ['default_effort', ['default_effort' => 'extreme']],
    'unknown icon' => ['icon', ['icon' => 'nope']],
    'unknown color' => ['color', ['color' => 'nope']],
    'expiry today' => ['expires_at', ['expires_at' => '2026-03-11']],
]);

it('accepts a name of 60 characters and a name that only another owner uses', function () {
    Queue::fake();
    ClaudeAccount::factory()->create(['name' => 'Work']);

    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm())->assertSessionHasNoErrors();
    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm(['name' => str_repeat('a', 60)]))->assertSessionHasNoErrors();

    expect(ClaudeAccount::query()->count())->toBe(3);
});

it('lets only admins create shared accounts, and the first one stays the shared default', function () {
    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm(['is_system' => true]))->assertForbidden();
    expect(ClaudeAccount::query()->count())->toBe(0);

    config(['claude-accounts.admin_user_ids' => [$this->user->id]]);
    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm(['is_system' => true]))->assertRedirect();
    $this->actingAs(User::factory()->admin()->create());
    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm(['is_system' => true, 'name' => 'Second']))->assertRedirect();
    $this->post(route('settings.claude-accounts.store'), newClaudeAccountForm(['is_system' => true]))->assertSessionHasErrors('name');

    expect(ClaudeAccount::query()->whereNull('owner_user_id')->count())->toBe(2)
        ->and(ClaudeAccount::globalSystemAccount()?->name)->toBe('Work');
});

it('replaces the secret only after the new one passes its check', function () {
    $account = ClaudeAccount::factory()->for($this->user, 'owner')->invalid()->create(['secret' => 'sk-ant-oat01-old']);

    answerClaudeKeyCheck(false, 'nope');
    $this->post(route('settings.claude-accounts.rotate', $account), ['secret' => HTTP_NEW_CLAUDE_SECRET])
        ->assertRedirect(route('settings.claude-accounts'))
        ->assertSessionHas('success', 'Yak is checking the new secret.')
        ->assertSessionHas('claudeAccountRunKind', "claude-account.validate:{$account->id}");
    expect($account->fresh()->secret)->toBe('sk-ant-oat01-old')
        ->and($account->fresh()->status)->toBe(ClaudeAccountStatus::Invalid)
        ->and($account->fresh()->last_error)->toBe('Authentication failed')
        ->and(ActionRun::query()->where('kind', "claude-account.validate:{$account->id}")->sole()->message)->toBe('nope');

    answerClaudeKeyCheck();
    $this->post(route('settings.claude-accounts.rotate', $account), ['secret' => HTTP_NEW_CLAUDE_SECRET, 'expires_at' => now()->addMonth()->toDateString()])->assertRedirect();
    $account->refresh();
    expect($account->secret)->toBe(HTTP_NEW_CLAUDE_SECRET)
        ->and($account->status)->toBe(ClaudeAccountStatus::Active)
        ->and($account->last_error)->toBeNull()
        ->and($account->expires_at->toDateString())->toBe(now()->addMonth()->toDateString());
});

it('queues the check of a replacement secret and keeps the stored one', function () {
    Queue::fake();
    $account = ClaudeAccount::factory()->for($this->user, 'owner')->create(['secret' => 'sk-ant-oat01-old']);

    $this->post(route('settings.claude-accounts.rotate', $account), ['secret' => HTTP_NEW_CLAUDE_SECRET])->assertRedirect();

    expect($account->fresh()->secret)->toBe('sk-ant-oat01-old');
    Queue::assertPushed(ValidateClaudeAccountJob::class, fn (ValidateClaudeAccountJob $job) => $job->accountId === $account->id
        && $job->replacementSecret === HTTP_NEW_CLAUDE_SECRET
        && $job->replacementExpiresAt === now()->addYear()->toIso8601String());
});

it('refuses a replacement of another kind or with a bad expiry', function () {
    Queue::fake();
    $token = ClaudeAccount::factory()->for($this->user, 'owner')->create();
    $key = ClaudeAccount::factory()->for($this->user, 'owner')->apiKey()->create();

    $this->post(route('settings.claude-accounts.rotate', $token), ['secret' => 'sk-ant-api03-other'])
        ->assertSessionHasErrors(['secret' => 'This account uses a setup token. Add the API key as a new account.']);
    $this->post(route('settings.claude-accounts.rotate', $key), ['secret' => HTTP_NEW_CLAUDE_SECRET])
        ->assertSessionHasErrors(['secret' => 'This account uses an API key. Add the setup token as a new account.']);
    $this->post(route('settings.claude-accounts.rotate', $token), ['secret' => HTTP_NEW_CLAUDE_SECRET, 'expires_at' => now()->toDateString()])
        ->assertSessionHasErrors('expires_at');

    Queue::assertNothingPushed();
});

it('unblocks the waiting threads after a rotation and starts each pending turn once', function () {
    $account = ClaudeAccount::factory()->for($this->user, 'owner')->invalid()->create();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner');
    $fakes['commands']->shouldReceive('turn')->twice();

    $runs = collect(range(1, 2))->map(function () use ($account) {
        $thread = Thread::factory()->create(['claude_account_id' => $account->id, 'blocked_reason' => ThreadBlockReason::AccountInvalid, 'blocked_at' => now()]);
        $task = YakTask::factory()->create(['thread_id' => $thread->id]);

        return TaskRun::factory()->create([
            'yak_task_id' => $task->id, 'thread_id' => $thread->id, 'claude_account_id' => $account->id,
            'turn_state' => TurnState::Pending, 'prompt_uuid' => fake()->uuid(), 'prompt' => 'go',
            'started_at' => now()->subMinute(), 'finished_at' => null,
        ]);
    });

    $this->post(route('settings.claude-accounts.rotate', $account), ['secret' => HTTP_NEW_CLAUDE_SECRET])->assertRedirect();

    $runs->each(fn (TaskRun $run) => expect($run->refresh()->turn_state)->toBe(TurnState::Running)->and($run->thread->refresh()->blocked_reason)->toBeNull());
});

it('accepts concurrency limits from 1 to 64', function (string $field, int $unchanged) {
    $account = ClaudeAccount::factory()->for($this->user, 'owner')->create();
    $update = fn (int $limit) => $this->patch(route('settings.claude-accounts.update', $account), [$field => $limit]);

    foreach ([0, 65] as $limit) {
        $update($limit)->assertSessionHasErrors($field);
        expect($account->fresh()->{$field})->toBe($unchanged);
    }

    foreach ([1, 64] as $limit) {
        $update($limit)->assertRedirect(route('settings.claude-accounts'));
        expect($account->fresh()->{$field})->toBe($limit);
    }
})->with([
    'turns' => ['max_concurrent_turns', 16],
    'deep reviews' => ['max_concurrent_deep_reviews', 2],
]);

it('saves effort, look, expiry and name on update and refuses bad values', function () {
    $account = ClaudeAccount::factory()->for($this->user, 'owner')->create(['name' => 'Mine']);
    ClaudeAccount::factory()->for($this->user, 'owner')->create(['name' => 'Taken']);
    $update = fn (array $data) => $this->patch(route('settings.claude-accounts.update', $account), $data);

    $update(['name' => 'Mine', 'default_effort' => 'high', 'default_model' => 'opus', 'expires_at' => '2027-03-01'])->assertSessionHasNoErrors();
    expect($account->fresh()->default_effort)->toBe('high')
        ->and($account->fresh()->default_model)->toBe('opus')
        ->and($account->fresh()->expires_at->toDateString())->toBe('2027-03-01');
    $update(['default_effort' => null, 'expires_at' => null]);
    expect($account->fresh()->default_effort)->toBeNull()->and($account->fresh()->expires_at)->toBeNull();

    foreach (['name' => 'Taken', 'default_effort' => 'extreme', 'default_model' => 'gpt', 'icon' => 'nope', 'color' => 'nope', 'expires_at' => 'soon'] as $field => $value) {
        $update([$field => $value])->assertSessionHasErrors($field);
    }

    $update(['name' => str_repeat('a', 61)])->assertSessionHasErrors('name');
    expect($account->fresh()->name)->toBe('Mine');
});

it('moves the default to the updated account and can take it away', function () {
    $first = ClaudeAccount::factory()->for($this->user, 'owner')->default()->create();
    $second = ClaudeAccount::factory()->for($this->user, 'owner')->create();

    $this->patch(route('settings.claude-accounts.update', $second), ['is_default' => true, 'name' => 'Renamed']);
    expect($first->fresh()->is_default)->toBeFalse()->and($second->fresh()->is_default)->toBeTrue()->and($second->fresh()->name)->toBe('Renamed');

    $this->patch(route('settings.claude-accounts.update', $second), ['name' => 'Again']);
    expect($second->fresh()->is_default)->toBeTrue();

    $this->patch(route('settings.claude-accounts.update', $second), ['is_default' => false]);
    expect($second->fresh()->is_default)->toBeFalse()->and($first->fresh()->is_default)->toBeFalse();
});

it('lets an admin move the shared default', function () {
    $first = ClaudeAccount::factory()->system()->default()->create();
    $second = ClaudeAccount::factory()->system()->create();
    $this->actingAs(User::factory()->admin()->create());

    $this->patch(route('settings.claude-accounts.update', $second), ['is_default' => true])->assertRedirect();

    expect(ClaudeAccount::globalSystemAccount()?->id)->toBe($second->id)->and($first->fresh()->is_default)->toBeFalse();
});

it('removes an account in a job', function () {
    Queue::fake();
    $account = ClaudeAccount::factory()->for($this->user, 'owner')->create();

    $this->delete(route('settings.claude-accounts.destroy', $account))->assertRedirect(route('settings.claude-accounts'));

    expect($account->fresh())->not->toBeNull()
        ->and(ActionRun::query()->where('kind', "claude-account.delete:{$account->id}")->sole()->status)->toBe('pending');
    Queue::assertPushed(DeleteClaudeAccountJob::class, fn (DeleteClaudeAccountJob $job) => $job->accountId === $account->id);
});

it('stops the idle runners of a removed account, keeps busy ones and keeps every thread', function () {
    $account = ClaudeAccount::factory()->for($this->user, 'owner')->create();
    $idle = Thread::factory()->create(['claude_account_id' => $account->id, 'runner_state' => RunnerState::Idle]);
    $busy = Thread::factory()->create(['claude_account_id' => $account->id, 'runner_state' => RunnerState::Idle]);
    TaskRun::factory()->create(['thread_id' => $busy->id, 'turn_state' => TurnState::Running]);
    // The thread moved to another account, and its runner still holds the removed one until the next turn.
    $switched = Thread::factory()->create(['claude_account_id' => ClaudeAccount::factory()->for($this->user, 'owner')->create()->id, 'runner_claude_account_id' => $account->id, 'runner_state' => RunnerState::Idle]);

    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('kill')->once()->withArgs(fn (Thread $thread) => $thread->is($idle));
    $commands->shouldReceive('kill')->once()->withArgs(fn (Thread $thread) => $thread->is($switched));
    app()->instance(ThreadCommands::class, $commands);

    $this->delete(route('settings.claude-accounts.destroy', $account))->assertRedirect();

    expect(ClaudeAccount::query()->find($account->id))->toBeNull()
        ->and($idle->fresh()->runner_state)->toBe(RunnerState::None)
        ->and($switched->fresh()->runner_state)->toBe(RunnerState::None)
        ->and($busy->fresh()->runner_state)->toBe(RunnerState::Idle)
        ->and($busy->fresh()->claude_account_id)->toBeNull();
});

it('forbids changes to the account of another person and, for members, to shared accounts', function () {
    Queue::fake();
    $theirs = ClaudeAccount::factory()->create(['name' => 'Theirs']);
    $shared = ClaudeAccount::factory()->system()->create(['name' => 'Shared']);

    foreach ([$theirs, $shared] as $account) {
        $this->post(route('settings.claude-accounts.rotate', $account), ['secret' => HTTP_NEW_CLAUDE_SECRET])->assertForbidden();
        $this->patch(route('settings.claude-accounts.update', $account), ['name' => 'x', 'is_default' => true])->assertForbidden();
        $this->delete(route('settings.claude-accounts.destroy', $account))->assertForbidden();
    }

    expect($theirs->fresh()->name)->toBe('Theirs')->and($shared->fresh()->name)->toBe('Shared')->and($shared->fresh()->is_default)->toBeFalse();
    Queue::assertNothingPushed();
});
