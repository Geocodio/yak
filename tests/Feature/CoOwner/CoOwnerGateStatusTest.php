<?php

use App\DataTransferObjects\ConfigSnapshot;
use App\Models\Repository;
use App\Models\User;
use App\Services\CoOwner\CoOwnerGateStatus;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;

beforeEach(function (): void {
    $this->repository = Repository::factory()->create();
});

function fakeGateStatusFiles(string $mode, bool $hasProfile = true, string $sha = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): void
{
    $files = ['config.yml' => "version: 1\nco_owner_gate:\n  mode: {$mode}\n"];
    if ($hasProfile) {
        $files['risk-profile.yml'] = concernsYaml();
    }
    fakeYakFiles($files, $sha);
}

function gateStatusFallback(Repository $repository, string $access): void
{
    $user = User::factory()->withGitHub()->create(['name' => 'Dana Whitfield']);
    $repository->update(['default_responsible_user_id' => $user->id]);
    $repository->unsetRelation('defaultResponsibleUser');
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $user), $access);
}

it('reports the mode, the concerns file and whether the fallback owner can write', function (string $mode, string $access, bool $resolves): void {
    fakeGateStatusFiles($mode);
    gateStatusFallback($this->repository, $access);

    expect(app(CoOwnerGateStatus::class)->for($this->repository))->toBe([
        'mode' => $mode,
        'source' => 'file',
        'profile' => ['path' => '.yak/risk-profile.yml', 'concernCount' => 2],
        'fallbackOwner' => ['name' => 'Dana Whitfield', 'resolves' => $resolves],
    ]);
})->with([
    'enforced, a writer' => ['enforce', 'write', true],
    'off, a reader' => ['off', 'read', false],
]);

it('reports no profile and no fallback owner when there are none', function (): void {
    fakeGateStatusFiles('enforce', hasProfile: false);

    expect(app(CoOwnerGateStatus::class)->for($this->repository))->toBe([
        'mode' => 'enforce', 'source' => 'none', 'profile' => null, 'fallbackOwner' => null,
    ]);
});

it('caches per repository and commit for ten minutes, but reads the fallback owner fresh', function (): void {
    fakeGateStatusFiles('enforce');
    app(CoOwnerGateStatus::class)->for($this->repository);

    fakeGateStatusFiles('off');
    gateStatusFallback($this->repository, 'write');

    expect(app(CoOwnerGateStatus::class)->for($this->repository))->toMatchArray(['mode' => 'enforce', 'fallbackOwner' => ['name' => 'Dana Whitfield', 'resolves' => true]])
        ->and(app(CoOwnerGateStatus::class)->for(Repository::factory()->create())['mode'])->toBe('off');

    $this->travel(599)->seconds();
    expect(app(CoOwnerGateStatus::class)->for($this->repository)['mode'])->toBe('enforce');

    $this->travel(1)->seconds();
    expect(app(CoOwnerGateStatus::class)->for($this->repository)['mode'])->toBe('off');

    fakeGateStatusFiles('enforce', sha: str_repeat('b', 40));
    expect(app(CoOwnerGateStatus::class)->for($this->repository)['mode'])->toBe('enforce');
});

it('does not cache a status read without a commit', function (): void {
    bindConfigSnapshot(new ConfigSnapshot('unreachable', null, null, 'GitHub is down', []));
    $status = app(CoOwnerGateStatus::class);

    expect($status->for($this->repository)['mode'])->toBe('off');
    config(['yak.co_owner_gate.default_mode' => 'enforce']);

    expect($status->for($this->repository)['mode'])->toBe('enforce');
});
