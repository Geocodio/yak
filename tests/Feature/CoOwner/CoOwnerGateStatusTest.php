<?php

use App\Models\Repository;
use App\Models\User;
use App\Services\CoOwner\CoOwnerGateStatus;
use App\Services\CoOwner\GitHubWriteAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    $this->repository = Repository::factory()->create(['github_full_name' => 'acme/api', 'default_branch' => 'main']);
    $GLOBALS['gateStatusAccess'] = [];
    $this->mock(GitHubWriteAccess::class, function ($mock) {
        $mock->shouldReceive('check')->andReturnUsing(fn ($repository, User $user): string => $GLOBALS['gateStatusAccess'][$user->github_login] ?? 'read');
        $mock->shouldReceive('hasWriteAccess')->andReturnUsing(fn ($repository, User $user): bool => ($GLOBALS['gateStatusAccess'][$user->github_login] ?? 'read') === 'write');
    });
});

function gateStatusUser(int $id, string $login, string $name, string $access = 'write'): User
{
    $GLOBALS['gateStatusAccess'][$login] = $access;

    return User::factory()->withGitHub($id, $login)->create(['name' => $name]);
}

function fakeGateStatus(string $mode, bool $withProfile = true): void
{
    $files = ['config.yml' => "version: 1\nco_owner_gate:\n  mode: {$mode}\n"];
    if ($withProfile) {
        $files['risk-profile.yml'] = "version: 2\nconcerns:\n" . implode('', array_map(
            fn (int $number): string => "  - name: Concern {$number}\n    approval: always_human\n    description: Code in area {$number}.\n",
            range(1, 6),
        ));
    }
    fakeYakFiles($files);
    fakeRiskMapGitHub([]);
}

it('reports an enforced gate with a resolving fallback owner', function () {
    $this->repository->update(['default_responsible_user_id' => gateStatusUser(3, 'dana', 'Dana Whitfield')->id]);
    fakeGateStatus('enforce');

    $status = app(CoOwnerGateStatus::class)->for($this->repository);

    expect($status)->toBe([
        'mode' => 'enforce',
        'source' => 'file',
        'profile' => ['path' => '.yak/risk-profile.yml', 'concernCount' => 6],
        'fallbackOwner' => ['name' => 'Dana Whitfield', 'resolves' => true],
    ]);
});

it('reports no profile and a none source without a concerns file', function () {
    fakeGateStatus('enforce', withProfile: false);

    $status = app(CoOwnerGateStatus::class)->for($this->repository);

    expect($status['profile'])->toBeNull()->and($status['source'])->toBe('none');
});

it('reports an enforced gate with no fallback owner', function () {
    fakeGateStatus('enforce');

    $status = app(CoOwnerGateStatus::class)->for($this->repository);

    expect($status['mode'])->toBe('enforce')->and($status['fallbackOwner'])->toBeNull();
});

it('reports an off gate with its concerns', function () {
    fakeGateStatus('off');

    $status = app(CoOwnerGateStatus::class)->for($this->repository);

    expect($status['mode'])->toBe('off')->and($status['profile']['concernCount'])->toBe(6);
});

it('serves the status from the cache for the same default-branch commit', function () {
    fakeGateStatus('enforce');

    app(CoOwnerGateStatus::class)->for($this->repository);
    $recorded = count(Http::recorded());
    app(CoOwnerGateStatus::class)->for($this->repository);

    expect(count(Http::recorded()))->toBe($recorded);
});

it('reads the fallback owner fresh even when the rest of the status is cached', function () {
    fakeGateStatus('enforce');

    expect(app(CoOwnerGateStatus::class)->for($this->repository)['fallbackOwner'])->toBeNull();

    $this->repository->update(['default_responsible_user_id' => gateStatusUser(3, 'dana', 'Dana Whitfield')->id]);

    expect(app(CoOwnerGateStatus::class)->for($this->repository->fresh())['fallbackOwner'])->toBe(['name' => 'Dana Whitfield', 'resolves' => true]);
});
