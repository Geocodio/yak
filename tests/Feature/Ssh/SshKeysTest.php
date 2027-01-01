<?php

use App\Enums\SshKeySource;
use App\Models\GithubKeySync;
use App\Models\SshKey;
use App\Models\User;
use App\Services\Ssh\InvalidSshKey;
use App\Services\Ssh\SshKeyDirectory;
use Illuminate\Database\UniqueConstraintViolationException;

require_once __DIR__ . '/../../Support/SshAreaHelpers.php';

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->directory = app(SshKeyDirectory::class);
});

it('stores an uploaded key without its comment, and refuses it a second time for anyone', function () {
    $paste = sshAreaKeyLine('me@laptop');

    $key = $this->directory->addUploaded($this->user, 'Laptop', $paste);

    expect($key->public_key)->not->toContain('me@laptop')
        ->and($key->type)->toBe('ssh-ed25519')
        ->and($key->source)->toBe(SshKeySource::Uploaded)
        ->and($key->fingerprint)->toStartWith('SHA256:')
        ->and(fn () => $this->directory->addUploaded($this->user, 'Again', $paste))->toThrow(InvalidSshKey::class, 'already added')
        ->and(fn () => $this->directory->addUploaded(User::factory()->create(), 'Second', $paste))->toThrow(InvalidSshKey::class, 'already added');
});

it('removes an own uploaded key, never a GitHub key or a key of another person', function () {
    $github = SshKey::factory()->forUser($this->user)->fromGithub()->create();
    $foreign = SshKey::factory()->create();
    $own = SshKey::factory()->forUser($this->user)->create();

    expect($this->directory->remove($this->user, $github))->toBeFalse()
        ->and($this->directory->remove($this->user, $foreign))->toBeFalse()
        ->and($this->directory->remove($this->user, $own))->toBeTrue()
        ->and(SshKey::pluck('id')->sort()->values()->all())->toBe([$github->id, $foreign->id]);
});

it('lists the uploaded and the GitHub keys of one person', function () {
    $uploaded = SshKey::factory()->forUser($this->user)->create();
    $github = SshKey::factory()->forUser($this->user)->fromGithub()->create();
    SshKey::factory()->create();

    expect(array_map(fn ($key) => $key->line(), $this->directory->keysFor($this->user)))->toBe([$uploaded->public_key, $github->public_key])
        ->and($this->directory->hasKeys($this->user))->toBeTrue()
        ->and($this->directory->hasKeys(User::factory()->create()))->toBeFalse()
        ->and($this->user->sshKeys()->uploaded()->pluck('id')->all())->toBe([$uploaded->id])
        ->and($this->user->sshKeys()->fromGithub()->pluck('id')->all())->toBe([$github->id])
        ->and($github->fresh()->source)->toBe(SshKeySource::Github)
        ->and($github->fresh()->github_added_at)->not->toBeNull();
});

it('finds the owner by exact fingerprint only', function () {
    $key = SshKey::factory()->forUser($this->user)->create();

    expect($this->directory->userForFingerprint($key->fingerprint)?->id)->toBe($this->user->id)
        ->and($this->directory->userForFingerprint(substr($key->fingerprint, 0, -1)))->toBeNull()
        ->and($this->directory->userForFingerprint(strtolower($key->fingerprint)))->toBeNull();
});

it('keeps a fingerprint unique and deletes the keys and the sync row with their person', function () {
    $key = SshKey::factory()->forUser($this->user)->create();
    GithubKeySync::factory()->forUser($this->user)->errored()->create();

    expect($this->user->githubKeySync->status)->toBe('error')
        ->and(fn () => SshKey::factory()->create(['fingerprint' => $key->fingerprint]))->toThrow(UniqueConstraintViolationException::class);

    $this->user->delete();

    expect(SshKey::where('user_id', $this->user->id)->count())->toBe(0)
        ->and(GithubKeySync::count())->toBe(0);
});
