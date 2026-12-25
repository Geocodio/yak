<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\ToolSource;
use App\Http\Controllers\Settings\GitHubAccountController;
use App\Http\Resources\Redesign\ThreadConnectionRequestsData;
use App\Jobs\SpreadPersonGhTokenJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\RequestGitHubLink;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\Repos\ThreadGhIdentity;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Request;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GithubProvider as GitHubProvider;
use Laravel\Socialite\Two\User as SocialiteUser;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';
require_once __DIR__ . '/../../Support/RecapHelpers.php';

/** @param  array<string, mixed>  $arguments */
function requestGitHubLink(User $person, $thread, array $arguments): array
{
    $response = app(RequestGitHubLink::class)->handle(new Request($arguments), new ToolCaller($person, $thread, ToolSource::Thread));

    return [$response->isError(), (string) $response->content()];
}

beforeEach(function () {
    Http::preventStrayRequests();
    [$this->thread, $this->priya, $this->jonas] = recapWorld();
    app(ThreadParticipants::class)->record($this->thread, $this->jonas);
    $this->turnCount = fn (): int => TaskRun::query()->where('thread_id', $this->thread->id)->count();
    $this->link = function (User $person): void {
        $provider = Mockery::mock(GitHubProvider::class);
        $provider->shouldReceive('getAccessTokenResponse')->with('the-code')->andReturn(['access_token' => 'gho_secret', 'refresh_token' => 'ghr_secret']);
        $provider->shouldReceive('userFromToken')->with('gho_secret')->andReturn((new SocialiteUser)->map(['id' => 4242, 'nickname' => 'priya', 'name' => 'Priya']));
        $provider->shouldReceive('setScopes')->andReturnSelf();
        $provider->shouldReceive('redirect')->andReturn(redirect('https://github.test/authorize'));
        Socialite::shouldReceive('driver')->with('github')->andReturn($provider);
        Http::fake(['api.github.com/*' => Http::response(['login' => 'priya']), 'github.com/*' => Http::response('')]);

        $this->actingAs($person)->get(route('settings.github.connect'));
        $this->withSession(['state' => 'state-1'])->get(route('settings.github.callback', ['state' => 'state-1', 'code' => 'the-code']));
    };
});

it('opens the card when the runner of a thread calls the tool', function () {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Re-run the lint job'));

    $result = app(YakToolRouter::class)->handle($this->thread, new YakToolCall('c1', 'request_github_link', ['reason' => 're-run the failed lint job on #412']));

    expect($result->content)->toContain('Connect GitHub card for Priya Nair')
        ->and($result->isError)->toBeFalse()
        ->and(ThreadGitHubLinkRequest::query()->sole()->user_id)->toBe($this->priya->id);
});

it('the tool opens one card for the turn\'s unlinked person and a second call updates the reason', function () {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Re-run the lint job'));

    [$isError, $text] = requestGitHubLink($this->priya, $this->thread, ['reason' => 're-run the failed lint job on #412. ']);
    [$isErrorAgain] = requestGitHubLink($this->priya, $this->thread, ['reason' => 'comment on #412']);

    $card = ThreadGitHubLinkRequest::query()->sole();
    expect($isError)->toBeFalse()
        ->and($text)->toBe('The thread shows a Connect GitHub card for Priya Nair. Tell them, and end your reply.')
        ->and($isErrorAgain)->toBeFalse()
        ->and($card->reason)->toBe('comment on #412')
        ->and($card->task_run_id)->toBe($this->thread->runs()->max('id'))
        ->and($card->user_id)->toBe($this->priya->id);
});

it('the tool refuses an empty reason', function (string $reason) {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Re-run the lint job'));

    [$isError] = requestGitHubLink($this->priya, $this->thread, ['reason' => $reason]);

    expect($isError)->toBeTrue()->and(ThreadGitHubLinkRequest::query()->count())->toBe(0);
})->with(['empty' => '', 'a period' => ' . ', 'too long' => str_repeat('a', 201)]);

it('the tool refuses on a person turn that already writes', function () {
    $this->priya->forceFill(['github_id' => 77, 'github_login' => 'priya', 'github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token'])->save();
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Re-run the lint job'));

    [$isError, $text] = requestGitHubLink($this->priya, $this->thread, ['reason' => 're-run the lint job']);

    expect($isError)->toBeTrue()->and($text)->toContain('already writes')->and(ThreadGitHubLinkRequest::query()->count())->toBe(0);
});

it('shows the person the connect button and everyone else the reason alone', function () {
    ThreadGitHubLinkRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'reason' => 're-run the failed lint job on #412']);
    ThreadGitHubLinkRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id, 'state' => 'done']);

    $forPriya = ThreadConnectionRequestsData::for($this->thread, $this->priya);
    $forJonas = ThreadConnectionRequestsData::for($this->thread, $this->jonas);

    expect($forPriya)->toHaveCount(1)
        ->and($forPriya[0])->toMatchArray(['kind' => 'github_link', 'reason' => 're-run the failed lint job on #412', 'personName' => 'Priya Nair', 'isForViewer' => true])
        ->and($forPriya[0]['signInUrl'])->toBe(GitHubAccountController::connectUrl('/threads/' . $this->thread->public_id))
        ->and($forJonas[0])->toMatchArray(['isForViewer' => false, 'signInUrl' => null]);
});

it('linking GitHub closes the card and continues the thread for that person', function () {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Re-run the lint job'), 'I need your GitHub account.');
    $card = ThreadGitHubLinkRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    $before = ($this->turnCount)();

    ($this->link)($this->priya);

    $turn = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();
    expect($card->refresh()->state)->toBe('done')
        ->and(($this->turnCount)())->toBe($before + 1)
        ->and($turn->driver_user_id)->toBe($this->priya->id)
        ->and($turn->prompt)->toContain('linked their GitHub account');

    startRecapTurn($this->thread, $turn);
    expect(ThreadGhIdentity::for($this->thread)->key())->toBe('person:' . $this->priya->id);
});

it('linking does not continue a thread whose last word is someone else\'s', function () {
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Re-run the lint job'), 'I need your GitHub account.');
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->jonas, 'Explain the board'), 'Explained it.');
    $card = ThreadGitHubLinkRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);
    $before = ($this->turnCount)();

    ($this->link)($this->priya);

    expect($card->refresh()->state)->toBe('done')
        ->and(($this->turnCount)())->toBe($before)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('collapses whitespace in the reason', function () {
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Re-run the lint job'));

    requestGitHubLink($this->priya, $this->thread, ['reason' => 're-run the failed lint job on #412. ']);

    expect(ThreadGitHubLinkRequest::query()->sole()->reason)->toBe('re-run the failed lint job on #412');
});

it('a token without a refresh token still gets the connect card', function () {
    $this->priya->forceFill(['github_id' => 77, 'github_login' => 'priya', 'github_access_token' => 'ghu_token', 'github_refresh_token' => null])->save();
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Re-run the lint job'));

    [$isError] = requestGitHubLink($this->priya, $this->thread, ['reason' => 're-run the lint job']);

    expect($isError)->toBeFalse()->and(ThreadGitHubLinkRequest::query()->count())->toBe(1);
});

it('the tool answers neutrally when the turn does not come from the person in Yak or Slack', function () {
    $run = recapAsk($this->thread, $this->priya, 'Re-run the lint job');
    ThreadTurnMessage::query()->where('task_run_id', $run->id)->update(['source' => 'github']);
    startRecapTurn($this->thread, $run);

    [$isError, $text] = requestGitHubLink($this->priya, $this->thread, ['reason' => 're-run the lint job']);

    expect($isError)->toBeTrue()->and($text)->toBe("Yak can't act on GitHub as the person who asked for this turn. Tell them.");
});

it('linking while a turn runs hands the running sandbox the new token', function () {
    Bus::fake([SpreadPersonGhTokenJob::class]);
    startRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Re-run the lint job'));
    ThreadGitHubLinkRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->priya->id]);

    ($this->link)($this->priya);

    Bus::assertDispatched(SpreadPersonGhTokenJob::class, fn (SpreadPersonGhTokenJob $job): bool => $job->userId === $this->priya->id);
});
