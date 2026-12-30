<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\ThreadVisibility;
use App\Enums\ToolSource;
use App\Http\Controllers\Settings\GitHubAccountController;
use App\Http\Resources\Redesign\ThreadConnectionRequestsData;
use App\Jobs\RecordThreadStatesJob;
use App\Jobs\SpreadPersonGhTokenJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\RequestGitHubLink;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Threads\Repos\ThreadGhIdentity;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Request;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GithubProvider as GitHubProvider;
use Laravel\Socialite\Two\User as SocialiteUser;

require_once __DIR__ . '/../../../Support/ConnectionHelpers.php';
require_once __DIR__ . '/../../../Support/RecapHelpers.php';

/** @return array{0: bool, 1: string} */
function commentAreaAskForGitHub(User $person, Thread $thread, string $reason): array
{
    $response = app(RequestGitHubLink::class)->handle(new Request(['reason' => $reason]), new ToolCaller($person, $thread, ToolSource::Thread));

    return [$response->isError(), (string) $response->content()];
}

it('opens one card for the unlinked person of the turn and refuses a reason that is empty or too long', function (): void {
    [$thread, $priya] = recapWorld();
    startRecapTurn($thread, recapAsk($thread, $priya, 'Re-run the lint job'));

    foreach (['', ' . ', str_repeat('a', 201)] as $reason) {
        expect(commentAreaAskForGitHub($priya, $thread, $reason)[0])->toBeTrue();
    }

    expect(ThreadGitHubLinkRequest::query()->count())->toBe(0);

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'request_github_link', ['reason' => str_repeat('a', 200)]));

    expect($result->isError)->toBeFalse()->and($result->content)->toContain('Connect GitHub card for Priya Nair');

    [$isError, $text] = commentAreaAskForGitHub($priya, $thread, "re-run the failed\n\n  lint job on #412. ");
    $card = ThreadGitHubLinkRequest::query()->sole();

    expect($isError)->toBeFalse()
        ->and($text)->toBe('The thread shows a Connect GitHub card for Priya Nair. Tell them, and end your reply.')
        ->and($card->reason)->toBe('re-run the failed lint job on #412')
        ->and($card->user_id)->toBe($priya->id)
        ->and($card->task_run_id)->toBe($thread->runs()->max('id'));
});

it('opens a card only for a person whose own request cannot write to GitHub yet', function (): void {
    [$thread, $priya] = recapWorld();
    $priya->forceFill(['github_id' => 77, 'github_login' => 'priya', 'github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token'])->save();
    $run = startRecapTurn($thread, recapAsk($thread, $priya, 'Re-run the lint job'));

    [$isError, $text] = commentAreaAskForGitHub($priya, $thread, 're-run the lint job');

    expect($isError)->toBeTrue()->and($text)->toContain('already writes')->and(ThreadGitHubLinkRequest::query()->count())->toBe(0);

    // A token that cannot be refreshed never reaches a sandbox, so it does not count as writing.
    $priya->forceFill(['github_refresh_token' => null])->save();

    expect(commentAreaAskForGitHub($priya, $thread, 're-run the lint job')[0])->toBeFalse()
        ->and(ThreadGitHubLinkRequest::query()->count())->toBe(1);

    ThreadTurnMessage::query()->where('task_run_id', $run->id)->update(['source' => 'github']);
    [$isError, $text] = commentAreaAskForGitHub($priya, $thread, 'another reason');

    expect($isError)->toBeTrue()
        ->and($text)->toBe("Yak can't act on GitHub as the person who asked for this turn. Tell them.")
        ->and(ThreadGitHubLinkRequest::query()->sole()->reason)->toBe('re-run the lint job');
});

it('shows the person the connect button and everyone else the reason alone', function (): void {
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $thread = Thread::factory()->create();
    ThreadGitHubLinkRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => $priya->id, 'reason' => 're-run the lint job']);
    ThreadGitHubLinkRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => $priya->id, 'state' => 'done']);

    $forPriya = ThreadConnectionRequestsData::for($thread, $priya);
    $forOther = ThreadConnectionRequestsData::for($thread, User::factory()->create());

    expect($forPriya)->toHaveCount(1)
        ->and($forPriya[0])->toMatchArray(['kind' => 'github_link', 'reason' => 're-run the lint job', 'personName' => 'Priya Nair', 'isForViewer' => true, 'signInUrl' => GitHubAccountController::connectUrl('/threads/' . $thread->public_id)])
        ->and($forOther[0])->toMatchArray(['isForViewer' => false, 'signInUrl' => null]);
});

it('closes the card of the person who links GitHub and goes on with the thread in their name', function (): void {
    [$thread, $priya, $jonas] = recapWorld();
    finishRecapTurn($thread, recapAsk($thread, $priya, 'Re-run the lint job'), 'I need your GitHub account.');
    $card = ThreadGitHubLinkRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => $priya->id]);
    $other = ThreadGitHubLinkRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => $jonas->id]);
    $runs = TaskRun::query()->count();
    Bus::fake([SpreadPersonGhTokenJob::class, RecordThreadStatesJob::class]);

    $provider = Mockery::mock(GitHubProvider::class);
    $provider->shouldReceive('getAccessTokenResponse')->with('the-code')->andReturn(['access_token' => 'gho_secret', 'refresh_token' => 'ghr_secret']);
    $provider->shouldReceive('userFromToken')->with('gho_secret')->andReturn((new SocialiteUser)->map(['id' => 4242, 'nickname' => 'priya', 'name' => 'Priya']));
    $provider->shouldReceive('setScopes')->andReturnSelf();
    $provider->shouldReceive('redirect')->andReturn(redirect('https://github.test/authorize'));
    Socialite::shouldReceive('driver')->with('github')->andReturn($provider);
    Http::fake(['api.github.com/*' => Http::response(['login' => 'priya']), 'github.com/*' => Http::response('')]);

    $this->actingAs($priya)->get(route('settings.github.connect'));
    $this->withSession(['state' => 'state-1'])->get(route('settings.github.callback', ['state' => 'state-1', 'code' => 'the-code']));

    $turn = TaskRun::query()->latest('id')->first();
    expect($card->refresh()->state)->toBe('done')
        ->and($other->refresh()->state)->toBe('open')
        ->and(TaskRun::query()->count())->toBe($runs + 1)
        ->and($turn->driver_user_id)->toBe($priya->id)
        ->and($turn->prompt)->toContain('linked their GitHub account');
    Bus::assertDispatched(SpreadPersonGhTokenJob::class, fn (SpreadPersonGhTokenJob $job): bool => $job->userId === $priya->id);

    startRecapTurn($thread, $turn);
    expect(ThreadGhIdentity::for($thread)->key())->toBe('person:' . $priya->id);
});

it('does not go on in the name of a person who lost access or no longer has the last word', function (): void {
    [$thread, $priya, $jonas] = recapWorld();
    finishRecapTurn($thread, recapAsk($thread, $priya, 'Re-run the lint job'), 'I need your GitHub account.');
    $card = ThreadGitHubLinkRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => $priya->id]);
    $counts = fn (): array => [TaskRun::query()->count(), PendingSteeringMessage::query()->count()];
    $before = $counts();

    $thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $jonas->id])->save();
    app(ConnectionReadyTurn::class)->startAfterGitHubLink($card);

    expect($counts())->toBe($before);

    $thread->forceFill(['visibility' => ThreadVisibility::Team])->save();
    finishRecapTurn($thread->refresh(), recapAsk($thread, $jonas, 'Explain the board'), 'Explained it.');
    $before = $counts();
    app(ConnectionReadyTurn::class)->startAfterGitHubLink($card);

    expect($counts())->toBe($before);
});
