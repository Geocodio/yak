<?php

use App\DataTransferObjects\TaskStop;
use App\Mail\AccountProblemMail;
use App\Models\ClaudeAccount;
use App\Models\User;
use App\Services\ClaudeAccounts\AccountNotifier;
use App\Services\ClaudeAccounts\UsageLimitNotice;
use App\Support\ReviewWording;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
});

function slackUser(string $slackId = 'U1'): User
{
    return User::factory()->create(['slack_user_id' => $slackId]);
}

function sentTexts(): array
{
    return Http::recorded()->map(fn ($pair) => $pair[0]->data())->all();
}

it('tells the owner an account went invalid without leaking details', function () {
    $owner = slackUser('UOWNER');
    $account = ClaudeAccount::factory()->for($owner, 'owner')->invalid()->create(['name' => 'Work']);

    app(AccountNotifier::class)->invalid($account);

    $sent = sentTexts();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['channel'])->toBe('UOWNER')
        ->and($sent[0]['text'])->toContain('Work')->toContain(route('settings.claude-accounts'))
        ->not->toContain($account->secret)
        ->not->toContain('setup_token')
        ->not->toContain('Authentication failed');
});

it('sends system account problems to the admins', function () {
    $admin = slackUser('UADMIN');
    slackUser('UOTHER');
    config(['claude-accounts.admin_user_ids' => [$admin->id]]);
    $account = ClaudeAccount::factory()->system()->create(['name' => 'Yak']);

    app(AccountNotifier::class)->expiringSoon($account);

    expect(collect(sentTexts())->pluck('channel')->all())->toBe(['UADMIN']);
});

it('sends a usage limit to the owner and the driver once each, and the name of the account only to its owner', function () {
    $owner = slackUser('UOWNER');
    $owner->update(['name' => 'Jane Cooper']);
    $driver = slackUser('UDRIVER');
    $account = ClaudeAccount::factory()->for($owner, 'owner')->create(['name' => 'Work']);

    app(AccountNotifier::class)->usageLimit($account, now()->addHour()->toImmutable(), $driver);
    app(AccountNotifier::class)->usageLimit($account, null, $owner);

    expect(collect(sentTexts())->pluck('channel')->all())->toBe(['UOWNER', 'UDRIVER', 'UOWNER'])
        ->and(sentTexts()[0]['text'])->toContain('"Work" hit')
        ->and(sentTexts()[1]['text'])->toContain("\"Jane's account\" hit")->not->toContain('Work');
});

it('skips users with direct messages turned off', function () {
    $owner = slackUser();
    $owner->forceFill(['direct_messages_enabled' => false])->save();
    $account = ClaudeAccount::factory()->for($owner, 'owner')->create();

    app(AccountNotifier::class)->invalid($account);

    Http::assertNothingSent();
});

it('emails the owner beside Slack with the account name and settings link', function () {
    $owner = slackUser('UOWNER');
    $account = ClaudeAccount::factory()->for($owner, 'owner')->invalid()->create(['name' => 'Work']);

    app(AccountNotifier::class)->invalid($account);

    Mail::assertSent(AccountProblemMail::class, 1);
    Mail::assertSent(AccountProblemMail::class, fn ($mail) => $mail->hasTo($owner->email)
        && str_contains($mail->envelope()->subject, 'Work')
        && str_contains($mail->render(), route('settings.claude-accounts'))
        && ! str_contains($mail->render(), $account->secret));
    expect(sentTexts())->toHaveCount(1);
});

it('emails a user without a Slack id and one with direct messages off', function () {
    $owner = User::factory()->create(['slack_user_id' => null, 'direct_messages_enabled' => false]);
    $account = ClaudeAccount::factory()->for($owner, 'owner')->create();

    app(AccountNotifier::class)->invalid($account);

    Mail::assertSent(AccountProblemMail::class, fn ($mail) => $mail->hasTo($owner->email));
    Http::assertNothingSent();
});

it('emails every admin for a system account', function () {
    $admins = User::factory()->count(2)->create();
    User::factory()->create();
    config(['claude-accounts.admin_user_ids' => $admins->pluck('id')->all()]);

    app(AccountNotifier::class)->expired(ClaudeAccount::factory()->system()->create());

    Mail::assertSent(AccountProblemMail::class, 2);
});

it('still sends Slack when the mail fails', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));
    $owner = slackUser('UOWNER');
    $account = ClaudeAccount::factory()->for($owner, 'owner')->create();

    app(AccountNotifier::class)->invalid($account);

    expect(sentTexts())->toHaveCount(1);
});

it('tells the owner of a limit once, however much work stops and until it resets', function () {
    $account = ClaudeAccount::factory()->for(slackUser('UOWNER'), 'owner')->create(['name' => 'Personal']);
    $resetsAt = now()->addDays(3)->toImmutable();
    $notice = app(UsageLimitNotice::class);

    $notice->send($account, $resetsAt);
    $notice->send($account, $resetsAt);
    $this->travel(2)->days();
    $notice->send($account, $resetsAt);
    expect(collect(sentTexts())->pluck('channel')->all())->toBe(['UOWNER']);

    $this->travel(2)->days();
    $notice->send($account, now()->addDays(7)->toImmutable());
    expect(sentTexts())->toHaveCount(2);
});

it('says on the pull request why a review stopped and when the limit resets, without the name of the account', function () {
    $this->travelTo('2026-03-02 09:30:00');
    $texts = fn (TaskStop $stop): array => ReviewWording::checkAccountStopped('Yak could not finish its check.', $stop);

    $weekly = $texts(TaskStop::claudeAccountUnavailable(false, 'Personal is at its limit', CarbonImmutable::parse('2026-03-07 13:00', 'UTC')));
    expect($weekly[0])->toBe('Stopped at a usage limit, resets 13:00 UTC on 7 March 2026')
        ->and($weekly[1])->toContain('/yak check')->not->toContain('Personal')
        ->and($texts(TaskStop::claudeAccountUnavailable(false, '', CarbonImmutable::parse('2026-03-02 13:00', 'UTC')))[0])->toBe('Stopped at a usage limit, resets 13:00 UTC')
        ->and($texts(TaskStop::claudeAccountUnavailable(true, ''))[0])->toBe('Stopped: the Claude account needs a new secret');
});
