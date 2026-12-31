<?php

use App\DataTransferObjects\TaskStop;
use App\DataTransferObjects\TurnTrackerChange;
use App\Mail\AccountProblemMail;
use App\Models\ClaudeAccount;
use App\Models\User;
use App\Services\ClaudeAccounts\AccountFailure;
use App\Services\ClaudeAccounts\AccountFailureKind;
use App\Services\ClaudeAccounts\AccountNotifier;
use App\Services\ClaudeAccounts\UsageLimitNotice;
use App\Support\ReviewWording;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

beforeEach(function () {
    Mail::fake();
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    $this->owner = User::factory()->create(['slack_user_id' => 'UOWNER', 'name' => 'Jane Cooper']);
    $this->account = ClaudeAccount::factory()->for($this->owner, 'owner')->create(['name' => 'Work', 'last_error' => 'Rejected by Claude']);
    $this->slack = fn (string $field): array => Http::recorded()->map(fn (array $pair) => $pair[0][$field])->all();
});

it('tells the owner once by Slack and email that the account stopped working, without details', function () {
    $this->account->markInvalid('Authentication failed');
    $this->account->markInvalid('Authentication failed');

    $text = ($this->slack)('text')[0];
    expect(($this->slack)('channel'))->toBe(['UOWNER'])
        ->and($text)->toContain('Work', route('settings.claude-accounts'))
        ->and($text)->not->toContain($this->account->secret)
        ->and($text)->not->toContain('setup_token')
        ->and($text)->not->toContain('Authentication failed');
    Mail::assertSent(AccountProblemMail::class, 1);
    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => $mail->hasTo($this->owner->email)
        && str_contains($mail->envelope()->subject, 'Work')
        && str_contains($mail->render(), route('settings.claude-accounts'))
        && ! str_contains($mail->render(), $this->account->secret)
        && ! str_contains($mail->render(), 'Authentication failed'));
});

it('tells every admin, and nobody else, about a shared account', function () {
    $admins = User::factory()->count(2)->create(['slack_user_id' => 'UADMIN']);
    User::factory()->create(['slack_user_id' => 'UOTHER']);
    config(['claude-accounts.admin_user_ids' => $admins->pluck('id')->all()]);

    ClaudeAccount::factory()->system()->create()->markInvalid('bad token');

    expect(($this->slack)('channel'))->toBe(['UADMIN', 'UADMIN']);
    Mail::assertSent(AccountProblemMail::class, 2);
    foreach ($admins as $admin) {
        Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => $mail->hasTo($admin->email));
    }
});

it('never puts the stored secret or the last error into a notice', function () {
    $account = ClaudeAccount::factory()->for($this->owner, 'owner')->invalid()->create(['last_error' => 'Rejected sk-ant-oat01-inside-error']);
    $notifier = app(AccountNotifier::class);

    $notifier->invalid($account);
    $notifier->expired($account);
    $notifier->expiringSoon($account);

    $sent = implode(' ', ($this->slack)('text')) . Mail::sent(AccountProblemMail::class)->map(fn (AccountProblemMail $mail): string => $mail->envelope()->subject . $mail->render())->implode(' ');
    expect(($this->slack)('text'))->toHaveCount(3)
        ->and($sent)->not->toContain($account->secret)
        ->and($sent)->not->toContain('sk-ant-oat01-inside-error');
});

it('sends a usage limit to the owner and the driver once each, and the name of the account only to its owner', function () {
    $driver = User::factory()->create(['slack_user_id' => 'UDRIVER']);

    app(AccountNotifier::class)->usageLimit($this->account, now()->addHour()->toImmutable(), $driver);
    app(AccountNotifier::class)->usageLimit($this->account, null, $this->owner);

    $texts = ($this->slack)('text');
    expect(($this->slack)('channel'))->toBe(['UOWNER', 'UDRIVER', 'UOWNER'])
        ->and($texts[0])->toContain('"Work" hit')
        ->and($texts[1])->toContain("\"Jane's account\" hit")
        ->and($texts[1])->not->toContain('Work');
    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => $mail->hasTo($driver->email)
        && ! str_contains($mail->envelope()->subject . $mail->render(), 'Work'));
});

it('emails a person without Slack or with direct messages off, and sends them no message', function (array $person) {
    $this->owner->forceFill($person)->save();

    app(AccountNotifier::class)->invalid($this->account);

    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => $mail->hasTo($this->owner->email));
    Http::assertNothingSent();
})->with([
    'direct messages off' => [['direct_messages_enabled' => false]],
    'no Slack id' => [['slack_user_id' => null, 'direct_messages_enabled' => false]],
]);

it('still sends Slack when the email fails', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));

    app(AccountNotifier::class)->invalid($this->account);

    expect(($this->slack)('channel'))->toBe(['UOWNER']);
});

it('keeps the account invalid when the notice fails', function () {
    $this->mock(AccountNotifier::class)->shouldReceive('invalid')->once()->andThrow(new RuntimeException('boom'));

    $this->account->markInvalid('bad token');

    expect($this->account->fresh()->last_error)->toBe('bad token');
});

it('notifies the owner when a running turn fails to authenticate', function () {
    bindTrackerChanges([new TurnTrackerChange(ended: true, failure: new AccountFailure(AccountFailureKind::AuthFailed))]);
    [$thread] = runningTurnFor();
    $thread->claudeAccount->forceFill(['owner_user_id' => $this->owner->id])->save();

    pushRunnerLine($thread->refresh(), 1, ['type' => 'assistant']);

    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => $mail->hasTo($this->owner->email));
});

it('tells the owner of a limit once, however much work stops and until it resets', function () {
    $resetsAt = now()->addDays(3)->toImmutable();
    $notice = app(UsageLimitNotice::class);

    $notice->send($this->account, $resetsAt);
    $notice->send($this->account, $resetsAt);
    $this->travel(2)->days();
    $notice->send($this->account, $resetsAt);
    expect(($this->slack)('channel'))->toBe(['UOWNER']);

    $this->travel(2)->days();
    $notice->send($this->account, now()->addDays(7)->toImmutable());
    expect(($this->slack)('channel'))->toBe(['UOWNER', 'UOWNER']);
});

it('says on the pull request why a review stopped and when the limit resets, without the name of the account', function () {
    $this->travelTo('2026-03-11 10:00:00');
    $texts = fn (TaskStop $stop): array => ReviewWording::checkAccountStopped('Yak could not finish its check.', $stop);

    $weekly = $texts(TaskStop::claudeAccountUnavailable(false, 'Personal is at its limit', CarbonImmutable::parse('2026-03-16 13:00', 'UTC')));

    expect($weekly[0])->toBe('Stopped at a usage limit, resets 13:00 UTC on 16 March 2026')
        ->and($weekly[1])->toContain('/yak check')
        ->and($weekly[1])->not->toContain('Personal')
        ->and($texts(TaskStop::claudeAccountUnavailable(false, '', CarbonImmutable::parse('2026-03-11 13:00', 'UTC')))[0])->toBe('Stopped at a usage limit, resets 13:00 UTC')
        ->and($texts(TaskStop::claudeAccountUnavailable(true, ''))[0])->toBe('Stopped: the Claude account needs a new secret');
});
