<?php

use App\Channels\GitHub\AppService;
use App\Enums\GitHubVisibility;
use App\Http\Controllers\Settings\GitHubAccountController;
use App\Jobs\Settings\ConnectGitHubAccountJob;
use App\Models\ActionRun;
use App\Models\GithubKeySync;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GithubProvider as GitHubProvider;
use Laravel\Socialite\Two\User as SocialiteUser;

/** @param  array<string, mixed>  $tokenResponse */
function fakeGitHubUser(int $id = 4242, string $login = 'amorgan', array $tokenResponse = ['access_token' => 'gho_secret']): void
{
    $provider = Mockery::mock(GitHubProvider::class);
    $provider->shouldReceive('getAccessTokenResponse')->with('the-code')->andReturn($tokenResponse);
    $provider->shouldReceive('userFromToken')->with('gho_secret')->andReturn((new SocialiteUser)->map(['id' => $id, 'nickname' => $login, 'name' => 'Someone']));
    $provider->shouldReceive('setScopes')->andReturnSelf();
    $provider->shouldReceive('redirect')->andReturn(redirect('https://github.test/authorize'));
    Socialite::shouldReceive('driver')->with('github')->andReturn($provider);
    Http::fake(['api.github.com/*' => Http::response(['login' => $login]), 'github.com/*' => Http::response('')]);
}

/** The callback as GitHub sends the person back: the state Socialite stored in the session, and a code. */
function githubCallback(mixed $test, array $query = []): mixed
{
    return $test->withSession(['state' => 'state-1'])->get(route('settings.github.callback', ['state' => 'state-1', 'code' => 'the-code', ...$query]));
}

it('builds the connect url with an optional return path', function () {
    expect(GitHubAccountController::connectUrl(null))->toBe(route('settings.github.connect'))
        ->and(GitHubAccountController::connectUrl('/tasks/12'))->toBe(route('settings.github.connect', ['return' => '/tasks/12']));
});

it('links the GitHub account in a job and returns to the profile', function () {
    $user = User::factory()->create();
    fakeGitHubUser();
    $this->actingAs($user);

    $this->get(route('settings.github.connect'))->assertRedirect();
    githubCallback($this)->assertRedirect(route('profile.edit'));

    $user->refresh();
    expect($user->github_id)->toBe(4242)
        ->and($user->github_login)->toBe('amorgan')
        ->and($user->github_linked_at)->not->toBeNull()
        ->and($user->hasLinkedGitHub())->toBeTrue();
});

it('counts the repositories that the person can open now, internal ones included', function () {
    config(['yak.channels.github.installation_id' => 42]);
    fakeGitHubUser();
    $this->mock(AppService::class)->shouldReceive('collaboratorPermission')->once()->with(42, 'acme/internal', 'amorgan')->andReturn(['user' => ['id' => 4242, 'permissions' => ['pull' => true]]]);
    askGitHubWhoOpensRepositories();
    Repository::factory()->create(['slug' => 'acme/internal', 'github_full_name' => 'acme/internal', 'github_visibility' => GitHubVisibility::Internal, 'people_read_at' => now()]);
    Repository::factory()->create(['slug' => 'acme/closed', 'people_read_at' => now()]);
    RepositoryPerson::factory()->create(['repository_id' => Repository::factory()->create(['slug' => 'acme/open', 'people_read_at' => now()])->id, 'github_id' => 4242]);
    $this->actingAs(User::factory()->create());

    githubCallback($this);

    expect(ActionRun::query()->where('kind', 'github.connect')->sole()->result)->toBe(['login' => 'amorgan', 'repositories' => 2]);
});

it('fetches the GitHub ssh keys as soon as the account is linked', function () {
    $user = User::factory()->create();
    Http::fake([
        'api.github.com/user/4242' => Http::response(['login' => 'amorgan']),
        'github.com/amorgan.keys' => Http::response("ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGq8Z1lKN0Cz3v8Ywq1z0Rk9yQ6m7bFQ3XzH2sJ4tN5p\n"),
    ]);
    fakeGitHubUser();
    $this->actingAs($user);

    $this->get(route('settings.github.connect'));
    githubCallback($this);

    expect(SshKey::query()->where('user_id', $user->id)->fromGithub()->count())->toBe(1)
        ->and(GithubKeySync::query()->find($user->id)?->status)->toBe('ok');
});

it('returns to a task page after linking', function () {
    fakeGitHubUser();
    $this->actingAs(User::factory()->create());

    $this->get(route('settings.github.connect', ['return' => '/tasks/12']));
    githubCallback($this)->assertRedirect('/tasks/12');
});

it('pulls the return path from the session once it is used', function () {
    fakeGitHubUser();
    $this->actingAs(User::factory()->create());

    $this->get(route('settings.github.connect', ['return' => '/tasks/12']));
    githubCallback($this)->assertRedirect('/tasks/12');
    githubCallback($this)->assertRedirect(route('profile.edit'));
});

it('ignores an unsafe return url', function (string $return) {
    fakeGitHubUser();
    $this->actingAs(User::factory()->create());

    $this->get(route('settings.github.connect', ['return' => $return]));
    githubCallback($this)->assertRedirect(route('profile.edit'));
})->with([
    '//evil.example',
    '/\\evil.example',
    '/%09/evil.example',
    '/%2F/evil.example',
    '/%2F%2Fevil.example',
    'https://evil.example',
    'tasks/12',
    "/tasks/\n12",
]);

it('shows the error when GitHub returns access_denied', function () {
    $user = User::factory()->create();
    fakeGitHubUser();
    $this->actingAs($user);

    $this->get(route('settings.github.callback', ['error' => 'access_denied']))
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasErrors(['github' => 'error=access_denied']);

    expect($user->refresh()->hasLinkedGitHub())->toBeFalse();
});

it('refuses a GitHub account linked to another user', function () {
    $owner = User::factory()->withGitHub(4242, 'amorgan')->create(['name' => 'Casey Brown']);
    $user = User::factory()->create();
    fakeGitHubUser();
    $this->actingAs($user);

    githubCallback($this)->assertRedirect(route('profile.edit'));

    $run = ActionRun::query()->where('kind', 'github.connect')->latest('id')->firstOrFail();
    expect($run->status)->toBe('failed')
        ->and($run->result)->toBe(['taken' => ['name' => 'Casey Brown', 'login' => 'amorgan']]);

    expect($owner->refresh()->github_id)->toBe(4242)
        ->and($user->refresh()->hasLinkedGitHub())->toBeFalse();
});

it('stores the user token GitHub returns when linking', function () {
    $this->freezeSecond();
    $user = User::factory()->create();
    fakeGitHubUser(tokenResponse: ['access_token' => 'gho_secret', 'refresh_token' => 'ghr_def', 'expires_in' => 28800, 'refresh_token_expires_in' => 15897600]);
    $this->actingAs($user);

    githubCallback($this);

    $user->refresh();
    expect($user->github_access_token)->toBe('gho_secret')
        ->and($user->github_refresh_token)->toBe('ghr_def')
        ->and($user->github_access_token_expires_at->equalTo(now()->addSeconds(28800)))->toBeTrue()
        ->and($user->github_refresh_token_expires_at->equalTo(now()->addSeconds(15897600)))->toBeTrue()
        ->and(DB::table('users')->where('id', $user->id)->value('github_access_token'))->not->toBe('gho_secret');
});

it('stores a user token that never expires', function () {
    $user = User::factory()->create();
    fakeGitHubUser();
    $this->actingAs($user);

    githubCallback($this);

    $user->refresh();
    expect($user->github_access_token)->toBe('gho_secret')
        ->and($user->github_refresh_token)->toBeNull()
        ->and($user->github_access_token_expires_at)->toBeNull()
        ->and($user->github_refresh_token_expires_at)->toBeNull();
});

it('forgets the user token on disconnect', function () {
    $user = User::factory()->withGitHub()->create();
    $user->forceFill([
        'github_access_token' => 'gho_secret',
        'github_refresh_token' => 'ghr_def',
        'github_access_token_expires_at' => now()->addHour(),
        'github_refresh_token_expires_at' => now()->addMonth(),
    ])->save();
    $this->actingAs($user);

    $this->delete(route('settings.github.disconnect'));

    $user->refresh();
    expect($user->github_access_token)->toBeNull()
        ->and($user->github_refresh_token)->toBeNull()
        ->and($user->github_access_token_expires_at)->toBeNull()
        ->and($user->github_refresh_token_expires_at)->toBeNull();
});

it('changes only the GitHub id, login, linked time and access token on linking', function () {
    $user = User::factory()->create();
    fakeGitHubUser();
    $this->actingAs($user);
    $before = $user->fresh()->getAttributes();
    $this->travel(1)->minute();

    githubCallback($this);

    $changed = array_keys(array_diff_assoc($user->fresh()->getAttributes(), $before));
    expect(array_values(array_diff($changed, ['updated_at'])))->toEqualCanonicalizing(['github_id', 'github_login', 'github_linked_at', 'github_access_token']);
});

it('disconnects the GitHub account', function () {
    $user = User::factory()->withGitHub()->create();
    $this->actingAs($user);

    $this->delete(route('settings.github.disconnect'))
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('success', 'GitHub disconnected.');

    $user->refresh();
    expect($user->github_id)->toBeNull()
        ->and($user->github_login)->toBeNull()
        ->and($user->github_linked_at)->toBeNull();
});

it('revokes cached github keys on disconnect', function () {
    $user = User::factory()->withGitHub()->create();
    SshKey::factory()->count(2)->create(['user_id' => $user->id, 'source' => 'github']);
    $manual = SshKey::factory()->create(['user_id' => $user->id, 'source' => 'uploaded']);
    GithubKeySync::query()->create(['user_id' => $user->id, 'github_id' => $user->github_id, 'status' => 'ok']);
    $this->actingAs($user);

    $this->delete(route('settings.github.disconnect'));

    expect(SshKey::query()->where('user_id', $user->id)->fromGithub()->count())->toBe(0)
        ->and(GithubKeySync::query()->find($user->id))->toBeNull()
        ->and(SshKey::query()->whereKey($manual->id)->exists())->toBeTrue();
});

it('requires authentication', function () {
    $this->get(route('settings.github.connect'))->assertRedirect(route('login'));
    $this->delete(route('settings.github.disconnect'))->assertRedirect(route('login'));
});

it('passes the linked account to the profile page', function () {
    $this->actingAs(User::factory()->withGitHub()->create());

    $this->get(route('profile.edit'))->assertInertia(fn ($page) => $page
        ->where('profile.github.login', 'amorgan')
        ->has('profile.github.linkedAt'));

    $this->actingAs(User::factory()->create());
    $this->get(route('profile.edit'))->assertInertia(fn ($page) => $page->where('profile.github', null));
});

it('reports a taken account when another user links it between the check and the save', function () {
    $user = User::factory()->create();
    User::factory()->create(['name' => 'Casey Brown']);
    fakeGitHubUser();
    $this->actingAs($user);

    // The racing user links the same GitHub id just before this user's save runs.
    User::saving(function (User $saving) use ($user) {
        if ($saving->is($user) && $saving->github_id !== null) {
            User::query()->where('name', 'Casey Brown')->update(['github_id' => 4242, 'github_login' => 'amorgan']);
        }
    });

    githubCallback($this)->assertRedirect(route('profile.edit'));

    $run = ActionRun::query()->where('kind', 'github.connect')->latest('id')->firstOrFail();
    expect($run->status)->toBe('failed')
        ->and($run->result)->toBe(['taken' => ['name' => 'Casey Brown', 'login' => 'amorgan']]);

    expect($user->fresh()->hasLinkedGitHub())->toBeFalse();
});

it('shows an error when GitHub sign-in state is invalid', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Queue::fake();
    Http::fake();

    $this->withSession(['state' => 'state-1'])->get(route('settings.github.callback', ['state' => 'other', 'code' => 'the-code']))
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasErrors(['github' => 'error=invalid_state']);

    Queue::assertNothingPushed();
    Http::assertNothingSent();
    expect($user->fresh()->hasLinkedGitHub())->toBeFalse();
});

it('only checks the state in the request and exchanges the code in a job', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Queue::fake();
    Http::fake();

    githubCallback($this)->assertRedirect(route('profile.edit'))->assertSessionHasNoErrors();

    Http::assertNothingSent();
    Queue::assertPushed(ConnectGitHubAccountJob::class, fn ($job) => $job instanceof ShouldBeEncrypted);
    $run = ActionRun::query()->where('kind', 'github.connect')->firstOrFail();
    expect($run->status)->toBe('pending')
        ->and(json_encode([$run->message, $run->result]))->not->toContain('the-code');
    expect($user->fresh()->hasLinkedGitHub())->toBeFalse();
});

it('finishes the connect in the job and names the account', function () {
    $user = User::factory()->create();
    fakeGitHubUser();
    $this->actingAs($user);

    githubCallback($this);

    $run = ActionRun::query()->where('kind', 'github.connect')->firstOrFail();
    expect($run->status)->toBe('done')
        ->and($run->result)->toBe(['login' => 'amorgan', 'repositories' => 0])
        ->and(json_encode($run->toArray()))->not->toContain('the-code')->not->toContain('gho_secret');
});

it('fails the run when GitHub rejects the code', function () {
    $user = User::factory()->create();
    $provider = Mockery::mock(GitHubProvider::class);
    $provider->shouldReceive('getAccessTokenResponse')->andThrow(new RuntimeException('bad_verification_code the-code'));
    Socialite::shouldReceive('driver')->with('github')->andReturn($provider);
    $this->actingAs($user);

    githubCallback($this);

    $run = ActionRun::query()->where('kind', 'github.connect')->firstOrFail();
    expect($run->status)->toBe('failed')->and($run->message)->not->toContain('the-code');
    expect($user->fresh()->hasLinkedGitHub())->toBeFalse();
});
