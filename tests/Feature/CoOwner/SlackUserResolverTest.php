<?php

use App\Channels\Slack\SenderPolicy;
use App\Models\User;
use App\Services\CoOwner\SlackUserResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    // The real policy decides who is a full member.
    app()->forgetInstance(SenderPolicy::class);
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
});

/** @param array<string, mixed> $member */
function fakeSlackProfile(array $member = [], bool $isKnown = true): void
{
    Http::fake([
        'slack.com/api/auth.test*' => Http::response(['ok' => true, 'team_id' => 'T1']),
        'slack.com/api/users.info*' => Http::response($isKnown
            ? ['ok' => true, 'user' => $member + ['team_id' => 'T1', 'profile' => ['email' => 'Dev@Example.com']]]
            : ['ok' => false, 'error' => 'user_not_found']),
    ]);
}

it('finds a person by their stored Slack id without calling Slack', function (): void {
    $user = User::factory()->create(['slack_user_id' => 'U1']);

    expect(app(SlackUserResolver::class)->userFor('U1')?->id)->toBe($user->id);
    Http::assertNothingSent();
});

it('links a full member by their profile email and stores the Slack id', function (): void {
    fakeSlackProfile();
    $user = User::factory()->create(['email' => 'dev@example.com']);

    expect(app(SlackUserResolver::class)->userFor('U2')?->id)->toBe($user->id)
        ->and($user->fresh()->slack_user_id)->toBe('U2');
    Http::assertSent(fn ($request): bool => $request->url() === 'https://slack.com/api/users.info?user=U2');
});

it('does not link anyone but a full member of the workspace', function (array $member, bool $isKnown): void {
    fakeSlackProfile($member, $isKnown);
    $user = User::factory()->create(['email' => 'dev@example.com']);

    expect(app(SlackUserResolver::class)->userFor('U4'))->toBeNull()
        ->and($user->fresh()->slack_user_id)->toBeNull();
})->with([
    'unknown to Slack' => [[], false],
    'guest' => [['is_restricted' => true], true],
    'single-channel guest' => [['is_ultra_restricted' => true], true],
    'stranger' => [['is_stranger' => true], true],
    'deactivated' => [['deleted' => true], true],
    'another workspace' => [['team_id' => 'T9'], true],
    'no email' => [['profile' => []], true],
]);

it('remembers a miss for a minute before it asks Slack again', function (): void {
    fakeSlackProfile();
    $resolver = app(SlackUserResolver::class);

    expect($resolver->userFor('U5'))->toBeNull();
    $asked = Http::recorded()->count();

    $this->travel(59)->seconds();
    expect($resolver->userFor('U5'))->toBeNull();
    Http::assertSentCount($asked);

    $user = User::factory()->create(['email' => 'dev@example.com']);
    $this->travel(1)->seconds();

    expect($resolver->userFor('U5')?->id)->toBe($user->id);
});

it('reports an unreachable Slack and asks again the next time', function (): void {
    Exceptions::fake();
    Http::fake([
        'slack.com/api/auth.test*' => Http::response(['ok' => true, 'team_id' => 'T1']),
        'slack.com/api/users.info*' => Http::sequence()
            ->pushResponse(fn () => throw new ConnectionException('timed out'))
            ->push(['ok' => true, 'user' => ['team_id' => 'T1', 'profile' => ['email' => 'dev@example.com']]])
            ->whenEmpty(Http::response(['ok' => true, 'user' => ['team_id' => 'T1']])),
    ]);
    $user = User::factory()->create(['email' => 'dev@example.com']);

    expect(app(SlackUserResolver::class)->userFor('U6'))->toBeNull()
        ->and(app(SlackUserResolver::class)->userFor('U6')?->id)->toBe($user->id);
    Exceptions::assertReported(ConnectionException::class);
});

it('does not call Slack without a bot token', function (): void {
    config(['yak.channels.slack.bot_token' => '']);
    Http::fake();

    expect(app(SlackUserResolver::class)->userFor('U7'))->toBeNull();
    Http::assertNothingSent();
});
