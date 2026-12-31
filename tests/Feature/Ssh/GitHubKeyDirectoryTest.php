<?php

use App\Models\GithubKeySync;
use App\Models\SshKey;
use App\Models\User;
use App\Services\Ssh\GitHubKeyDirectory;
use App\Services\Ssh\SshPublicKey;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

require_once __DIR__ . '/../../Support/SshAreaHelpers.php';

beforeEach(function () {
    $this->user = User::factory()->create(['github_id' => 4242, 'github_login' => 'old-name']);
    $this->directory = app(GitHubKeyDirectory::class);
    // What GitHub answers; a test changes it between two refreshes.
    $this->github = (object) ['login' => 'dana', 'accountStatus' => 200, 'keys' => sshAreaKeyLine(), 'keysStatus' => 200];
    $github = $this->github;
    Http::fake([
        'api.github.com/user/*' => fn () => Http::response(['login' => $github->login], $github->accountStatus),
        'github.com/*.keys' => fn () => Http::response($github->keys, $github->keysStatus),
    ]);
});

it('asks GitHub again only when forced or after five minutes', function () {
    $this->directory->refresh($this->user);
    $this->directory->refresh($this->user);
    Http::assertSentCount(2);

    $this->directory->refresh($this->user, true);
    Http::assertSentCount(4);

    $this->travel(301)->seconds();
    $this->directory->refresh($this->user);
    Http::assertSentCount(6);
});

it('remembers an account without keys for fifteen minutes', function () {
    $this->github->keys = '';

    expect($this->directory->refresh($this->user)->status)->toBe('empty');

    $this->travel(600)->seconds();
    $this->directory->refresh($this->user);
    Http::assertSentCount(2);

    $this->travel(301)->seconds();
    $this->directory->refresh($this->user);
    Http::assertSentCount(4);
});

it('takes an unknown account or an unsafe login for no account, builds no URL from it and remembers that', function (int $status, string $login) {
    $this->github->accountStatus = $status;
    $this->github->login = $login;

    expect($this->directory->refresh($this->user)->status)->toBe('unknown_account');
    $this->directory->refresh($this->user);

    Http::assertSentCount(1);
})->with([
    'not found' => [404, 'dana'],
    'unsafe login' => [200, '../evil?x=1'],
]);

it('follows a renamed login through the numeric id', function () {
    $this->github->login = 'new-name';

    expect($this->directory->refresh($this->user)->github_login)->toBe('new-name');
    Http::assertSent(fn ($request) => $request->url() === 'https://api.github.com/user/4242');
    Http::assertSent(fn ($request) => $request->url() === 'https://github.com/new-name.keys');
});

it('removes the keys that disappeared from GitHub', function () {
    $kept = sshAreaKeyLine();
    $this->github->keys = $kept . "\n" . sshAreaKeyLine();
    $this->directory->refresh($this->user);
    expect($this->user->sshKeys()->count())->toBe(2);

    $this->github->keys = $kept;
    $this->directory->refresh($this->user, true);
    expect($this->user->sshKeys()->pluck('public_key')->all())->toBe([$kept]);

    $this->github->keys = '';
    $this->directory->refresh($this->user, true);
    expect($this->user->sshKeys()->count())->toBe(0);
});

it('keeps stale keys while GitHub errors, for seven days', function () {
    $this->directory->refresh($this->user);
    $this->github->accountStatus = 502;

    $sync = $this->directory->refresh($this->user, true);

    expect($sync->status)->toBe('error')
        ->and($sync->stale_since)->not->toBeNull()
        ->and($this->user->sshKeys()->fromGithub()->count())->toBe(1)
        ->and($this->directory->isStale($this->user))->toBeTrue();

    $this->travel(6)->days();
    $this->directory->refresh($this->user, true);
    expect($this->user->sshKeys()->fromGithub()->count())->toBe(1);

    $this->travel(2)->days();
    $this->directory->refresh($this->user, true);

    expect($this->user->sshKeys()->fromGithub()->count())->toBe(0);
});

it('clears the stale flag after a good refresh', function () {
    GithubKeySync::factory()->forUser($this->user)->errored()->create();

    $this->directory->refresh($this->user, true);

    expect($this->directory->isStale($this->user))->toBeFalse();
});

it('skips a key that another person already owns', function () {
    $line = sshAreaKeyLine();
    $other = SshKey::factory()->create(['public_key' => $line, 'fingerprint' => SshPublicKey::parse($line)->fingerprint]);
    $own = sshAreaKeyLine();
    $this->github->keys = $line . "\n" . $own;

    $this->directory->refresh($this->user);

    expect($this->user->sshKeys()->pluck('public_key')->all())->toBe([$own])
        ->and($other->fresh()->user_id)->not->toBe($this->user->id);
});

it('forgets the GitHub keys of a person who unlinked GitHub and keeps the uploaded ones', function () {
    $this->user->forceFill(['github_id' => null])->save();
    SshKey::factory()->forUser($this->user)->fromGithub()->create();
    $uploaded = SshKey::factory()->forUser($this->user)->create();
    GithubKeySync::factory()->forUser($this->user)->create();

    expect($this->directory->refresh($this->user)->status)->toBe('unknown_account')
        ->and(SshKey::pluck('id')->all())->toBe([$uploaded->id])
        ->and(GithubKeySync::count())->toBe(0);
    Http::assertNothingSent();
});

it('drops the keys of a previous GitHub identity, even when GitHub errors', function () {
    SshKey::factory()->forUser($this->user)->fromGithub()->create();
    GithubKeySync::factory()->create(['user_id' => $this->user->id, 'github_id' => 1]);
    $this->github->accountStatus = 500;

    $this->directory->refresh($this->user);

    expect($this->user->sshKeys()->fromGithub()->count())->toBe(0);
});

it('sweeps only the accounts whose cache time has passed', function () {
    $this->github->accountStatus = 404;
    $rows = [1 => ['ok', 60], 2 => ['ok', 400], 3 => ['error', 400], 4 => ['empty', 600], 5 => ['empty', 1000], 6 => ['unknown_account', 1000]];
    foreach ($rows as $githubId => [$status, $secondsAgo]) {
        $person = User::factory()->create(['github_id' => $githubId]);
        GithubKeySync::factory()->forUser($person)->create(['status' => $status, 'checked_at' => now()->subSeconds($secondsAgo)]);
    }

    $this->artisan('yak:ssh-sweep')->assertSuccessful();

    expect(Http::recorded()->map(fn (array $pair) => basename($pair[0]->url()))->sort()->values()->all())->toBe(['2', '3', '5', '6']);
});

it('sweeps at most fifty accounts in one run', function () {
    $this->github->accountStatus = 404;
    foreach (range(1, 51) as $githubId) {
        $person = User::factory()->create(['github_id' => $githubId]);
        GithubKeySync::factory()->forUser($person)->create(['checked_at' => now()->subSeconds(1000)]);
    }

    $this->artisan('yak:ssh-sweep')->assertSuccessful();

    Http::assertSentCount(50);
});

it('schedules the sweep hourly', function () {
    $event = collect(Schedule::events())->first(fn ($event) => str_contains((string) $event->command, 'yak:ssh-sweep'));

    expect($event?->expression)->toBe('0 * * * *');
});
