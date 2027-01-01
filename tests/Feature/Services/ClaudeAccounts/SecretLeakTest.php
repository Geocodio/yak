<?php

use App\DataTransferObjects\AccountValidation;
use App\Enums\ClaudeAccountStatus;
use App\Jobs\Settings\ValidateClaudeAccountJob;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountValidator;
use App\Services\Threads\AuthProxyPlaceholders;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;

const LEAKED_SECRET = 'sk-ant-oat01-leakcheckvalue1234567890abcdef';

it('keeps a pasted secret out of the response, session, logs, account and run when the check fails', function (Closure $answer) {
    $this->mock(AuthProxyPlaceholders::class)->shouldIgnoreMissing('yakph-placeholder')->shouldReceive('issue')->andReturn('yakph-placeholder');
    Process::fake(['*' => $answer]);
    $logged = '';
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged .= $event->message . json_encode($event->context);
    });

    $response = $this->actingAs(User::factory()->create())->post(route('settings.claude-accounts.store'), ['kind' => 'setup_token', 'secret' => LEAKED_SECRET, 'name' => 'Work']);

    $account = ClaudeAccount::query()->sole();
    $run = ActionRun::query()->where('kind', ValidateClaudeAccountJob::runKind($account))->sole();
    $response->assertRedirect();
    expect($account->status)->toBe(ClaudeAccountStatus::Invalid)
        ->and($run->status)->toBe('failed')
        ->and($response->getContent())->not->toContain(LEAKED_SECRET)
        ->and(json_encode(session()->all()))->not->toContain(LEAKED_SECRET)
        ->and($logged)->not->toContain(LEAKED_SECRET)
        ->and(json_encode($run->toArray()))->not->toContain(LEAKED_SECRET)
        ->and($account->toJson())->not->toContain(LEAKED_SECRET)
        ->and($account->toJson())->not->toContain('"secret"');
})->with([
    'rejected with 401' => [fn () => Process::result(output: '401 unauthorized ' . LEAKED_SECRET, exitCode: 1)],
    'other error that echoes it' => [fn () => Process::result(output: json_encode(['is_error' => true, 'result' => 'boom ' . LEAKED_SECRET]), errorOutput: LEAKED_SECRET, exitCode: 1)],
    'process throws' => [fn () => throw new RuntimeException('failed with ' . LEAKED_SECRET)],
]);

it('hides a replacement secret in the error of the run, and keeps the account as it was', function () {
    $this->mock(ClaudeAccountValidator::class)->shouldReceive('validate')->once()->andReturn(new AccountValidation(false, 'boom ' . LEAKED_SECRET));
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->for($user, 'owner')->create(['secret' => 'sk-ant-oat01-the-earlier-one']);

    $this->actingAs($user)->post(route('settings.claude-accounts.rotate', $account), ['secret' => LEAKED_SECRET])->assertRedirect();

    $run = ActionRun::query()->where('kind', ValidateClaudeAccountJob::runKind($account))->sole();
    expect($run->status)->toBe('failed')
        ->and(json_encode($run->toArray()))->toContain('boom [hidden]')
        ->and(json_encode($run->toArray()))->not->toContain(LEAKED_SECRET)
        ->and($account->fresh())->status->toBe(ClaudeAccountStatus::Active)->secret->toBe('sk-ant-oat01-the-earlier-one');
});
