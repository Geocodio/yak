<?php

use App\Enums\GitHubVisibility;
use App\Enums\TemplateCopyStatus;
use App\Models\Repository;
use App\Models\SandboxTemplateCopy;
use App\Services\Sandboxes\TemplateCopies;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    Process::preventStrayProcesses();
    $this->freezeSecond();
    config()->set('yak.sandbox.base_version', 15);
    config()->set('yak.sandbox.base_extras_hash', '');
});

function templateCopies(): TemplateCopies
{
    return app(TemplateCopies::class);
}

function repositoryWithTemplate(string $slug = 'app', int $version = 1, array $attributes = []): Repository
{
    return Repository::factory()->create(['slug' => $slug, 'sandbox_snapshot' => "yak-tpl-{$slug}/ready-v{$version}", ...$attributes]);
}

function copyOf(Repository $repository, int $version = 1, TemplateCopyStatus $status = TemplateCopyStatus::Ready, array $attributes = []): SandboxTemplateCopy
{
    return SandboxTemplateCopy::factory()->create([
        'repository_id' => $repository->id,
        'source' => "yak-tpl-{$repository->slug}/ready-v{$version}",
        'version' => (string) $version,
        'container' => "yak-tpl-{$repository->slug}-r{$repository->id}-v{$version}",
        'status' => $status,
        ...$attributes,
    ]);
}

/** @param list<SandboxTemplateCopy> $copies */
function containersOf(array $copies): array
{
    return collect($copies)->pluck('container')->sort()->values()->all();
}

test('names a copy after its template and version', function (): void {
    expect(TemplateCopies::containerName('yak-tpl-app', '12'))->toBe('yak-tpl-app-v12')
        ->and(TemplateCopies::containerName('yak-base', '15-0123456789ab'))->toBe('yak-base-v15-0123456789ab');
});

test('cuts a long name to 63 characters and keeps two long names apart', function (): void {
    $start = 'yak-tpl-' . str_repeat('a', 60);

    $first = TemplateCopies::containerName("{$start}-one", '12');
    $second = TemplateCopies::containerName("{$start}-two", '12');

    expect($first)->toHaveLength(63)
        ->toEndWith('-' . substr(sha1("{$start}-one-v12"), 0, 8) . '-v12')
        ->and($second)->not->toBe($first);
});

test('keeps a name of exactly 63 characters', function (): void {
    $template = str_repeat('a', 60);

    expect(TemplateCopies::containerName($template, '1'))->toBe("{$template}-v1");
});

test('creates pending rows for the base image and every current template', function (): void {
    config()->set('yak.sandbox.base_extras_hash', '0123456789ab');
    $repository = repositoryWithTemplate('app', 12, ['sandbox_base_extras_hash' => '0123456789ab']);

    $due = templateCopies()->sync('runner-1');

    expect(containersOf($due))->toBe(['yak-base-v15-0123456789ab', "yak-tpl-app-r{$repository->id}-v12"]);
    $this->assertDatabaseHas('sandbox_template_copies', ['server' => 'runner-1', 'repository_id' => null, 'source' => 'yak-base/ready', 'version' => '15-0123456789ab', 'status' => 'pending']);
    $this->assertDatabaseHas('sandbox_template_copies', ['server' => 'runner-1', 'repository_id' => $repository->id, 'source' => 'yak-tpl-app/ready-v12', 'version' => '12', 'status' => 'pending']);

    templateCopies()->sync('runner-1');

    expect(SandboxTemplateCopy::query()->count())->toBe(2);
});

test('creates nothing for the main server', function (): void {
    repositoryWithTemplate();

    expect(templateCopies()->sync('local'))->toBe([])
        ->and(SandboxTemplateCopy::query()->count())->toBe(0);
});

test('copies the template a renamed repository still points at', function (): void {
    $repository = repositoryWithTemplate('old-name');
    $repository->update(['slug' => 'new-name']);

    templateCopies()->sync('runner-1');

    $this->assertDatabaseHas('sandbox_template_copies', ['source' => 'yak-tpl-old-name/ready-v1', 'container' => "yak-tpl-old-name-r{$repository->id}-v1"]);
});

test('creates no row for the workspace, a repository without a template or a snapshot without a version', function (): void {
    Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once();
    Repository::workspace()->update(['sandbox_snapshot' => 'yak-tpl-workspace/ready-v1', 'sandbox_base_version' => 15]);
    Repository::factory()->pendingSetup()->create();
    repositoryWithTemplate('legacy', 1, ['sandbox_snapshot' => 'yak-tpl-legacy/ready']);

    templateCopies()->sync('runner-1');
    templateCopies()->sync('runner-1');

    expect(SandboxTemplateCopy::query()->pluck('container')->all())->toBe(['yak-base-v15']);
});

test('drops the copies of a public repository whose template had private access', function (): void {
    $repository = repositoryWithTemplate('app', 1, ['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => false]);
    $copy = copyOf($repository);

    $due = templateCopies()->sync('runner-1');

    expect(containersOf($due))->toBe(['yak-base-v15'])
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting)
        ->and(SandboxTemplateCopy::query()->count())->toBe(2);
});

test('deletes the copies of a deleted repository, also when its name comes back', function (): void {
    $repository = repositoryWithTemplate();
    $copy = copyOf($repository);
    $repository->delete();
    $returned = repositoryWithTemplate();

    $due = templateCopies()->sync('runner-1');

    expect($copy->refresh())->status->toBe(TemplateCopyStatus::Deleting)->repository_id->toBeNull()
        ->and(containersOf($due))->toBe(['yak-base-v15', "yak-tpl-app-r{$returned->id}-v1"]);
});

test('offers a row again only when it is due', function (TemplateCopyStatus $status, string $column, ?int $minutesAgo, bool $isDue): void {
    $copy = copyOf(repositoryWithTemplate(), status: $status, attributes: [$column => $minutesAgo === null ? null : now()->subMinutes($minutesAgo)]);

    expect(in_array($copy->container, containersOf(templateCopies()->sync('runner-1')), true))->toBe($isDue);
})->with([
    'pending, never tried' => [TemplateCopyStatus::Pending, 'last_attempt_at', null, true],
    'pending, just tried' => [TemplateCopyStatus::Pending, 'last_attempt_at', 19, false],
    'pending, tried long ago' => [TemplateCopyStatus::Pending, 'last_attempt_at', 21, true],
    'copying' => [TemplateCopyStatus::Copying, 'started_at', 19, false],
    'copying, stuck' => [TemplateCopyStatus::Copying, 'started_at', 21, true],
    'failed' => [TemplateCopyStatus::Failed, 'last_attempt_at', 59, false],
    'failed an hour ago' => [TemplateCopyStatus::Failed, 'last_attempt_at', 61, true],
    'ready' => [TemplateCopyStatus::Ready, 'last_attempt_at', 120, false],
    'deleting' => [TemplateCopyStatus::Deleting, 'last_attempt_at', 120, false],
]);

test('keeps an old version until ten minutes after the new one is ready', function (): void {
    $repository = repositoryWithTemplate('app', 2);
    $old = copyOf($repository, 1);

    templateCopies()->sync('runner-1');

    expect($old->refresh())->status->toBe(TemplateCopyStatus::Ready)->replaced_at->toBeNull();

    SandboxTemplateCopy::query()->where('container', "yak-tpl-app-r{$repository->id}-v2")->update(['status' => TemplateCopyStatus::Ready]);
    templateCopies()->sync('runner-1');

    expect($old->refresh())->status->toBe(TemplateCopyStatus::Ready)->replaced_at->not->toBeNull();

    $this->travel(9)->minutes();
    templateCopies()->sync('runner-1');

    expect($old->refresh()->status)->toBe(TemplateCopyStatus::Ready);

    $this->travel(1)->minutes();
    templateCopies()->sync('runner-1');

    expect($old->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
});

test('keeps a replaced base image for ten minutes too', function (): void {
    templateCopies()->sync('runner-1');
    SandboxTemplateCopy::query()->update(['status' => TemplateCopyStatus::Ready]);
    config()->set('yak.sandbox.base_version', 16);
    templateCopies()->sync('runner-1');
    SandboxTemplateCopy::query()->update(['status' => TemplateCopyStatus::Ready]);
    templateCopies()->sync('runner-1');
    $this->travel(10)->minutes();
    templateCopies()->sync('runner-1');

    expect(templateCopies()->deletable('runner-1')->pluck('container')->all())->toBe(['yak-base-v15']);
});

test('deletes an old version that never became ready', function (TemplateCopyStatus $status, int $startedMinutesAgo, TemplateCopyStatus $expected): void {
    $old = copyOf(repositoryWithTemplate('app', 2), 1, $status, ['started_at' => now()->subMinutes($startedMinutesAgo)]);

    templateCopies()->sync('runner-1');

    expect($old->refresh()->status)->toBe($expected);
})->with([
    'pending' => [TemplateCopyStatus::Pending, 0, TemplateCopyStatus::Deleting],
    'failed' => [TemplateCopyStatus::Failed, 0, TemplateCopyStatus::Deleting],
    'still copying' => [TemplateCopyStatus::Copying, 1, TemplateCopyStatus::Copying],
    'stuck copying' => [TemplateCopyStatus::Copying, 21, TemplateCopyStatus::Deleting],
]);

test('revokes every copy of one repository on every server', function (): void {
    $repository = repositoryWithTemplate();
    copyOf($repository);
    copyOf($repository, attributes: ['server' => 'runner-2', 'status' => TemplateCopyStatus::Copying]);
    $other = copyOf(repositoryWithTemplate('other'));

    templateCopies()->revoke($repository);

    expect(templateCopies()->deletable('runner-1'))->toHaveCount(1)
        ->and(templateCopies()->deletable('runner-2'))->toHaveCount(1)
        ->and($other->refresh()->status)->toBe(TemplateCopyStatus::Ready);
});

test('a revoked row does not become ready again', function (): void {
    $repository = repositoryWithTemplate();
    $copy = copyOf($repository, status: TemplateCopyStatus::Copying);

    templateCopies()->revoke($repository);

    expect($copy->updateIfStatus(TemplateCopyStatus::Copying, ['status' => TemplateCopyStatus::Ready]))->toBeFalse()
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
});

test('keeps the repository id readable in a cut name', function (): void {
    $template = 'yak-tpl-' . str_repeat('a', 60);

    expect(TemplateCopies::containerName($template, '12', 345))->toHaveLength(63)
        ->toEndWith('-' . substr(sha1("{$template}-r345-v12"), 0, 8) . '-r345-v12');
});

test('gives two repositories with one template name their own containers', function (): void {
    $first = repositoryWithTemplate('a/b', 1, ['sandbox_snapshot' => 'yak-tpl-a-b/ready-v1']);
    $second = repositoryWithTemplate('a-b', 2);

    expect(containersOf(templateCopies()->sync('runner-1')))
        ->toContain("yak-tpl-a-b-r{$first->id}-v1", "yak-tpl-a-b-r{$second->id}-v2");
});

test('deletes a row of the same container with another owner or source', function (string $column, Closure $value): void {
    $repository = repositoryWithTemplate();
    $copy = copyOf($repository, attributes: [$column => $value()]);

    $due = templateCopies()->sync('runner-1');

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting)
        ->and(containersOf($due))->toBe(['yak-base-v15']);
})->with([
    'another owner' => ['repository_id', fn () => Repository::factory()->pendingSetup()->create()->id],
    'another source' => ['source', fn () => 'yak-tpl-other/ready-v1'],
]);

test('a ready row of another source does not replace the old version', function (): void {
    $repository = repositoryWithTemplate('app', 2);
    $old = copyOf($repository, 1);
    copyOf($repository, 2, attributes: ['source' => 'yak-tpl-other/ready-v2']);

    templateCopies()->sync('runner-1');

    expect($old->refresh()->replaced_at)->toBeNull();
});

test('copies none of the repositories that share one snapshot', function (): void {
    Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once();
    $renamed = repositoryWithTemplate('app');
    $copy = copyOf($renamed);
    $renamed->update(['slug' => 'app-renamed']);
    repositoryWithTemplate('app', 1, ['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => true]);

    templateCopies()->sync('runner-1');
    $due = templateCopies()->sync('runner-1');

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting)
        ->and(containersOf($due))->toBe(['yak-base-v15']);
});

test('copies nothing of an inactive repository', function (): void {
    $repository = repositoryWithTemplate('app', 1, ['is_active' => false]);
    $copy = copyOf($repository);

    $due = templateCopies()->sync('runner-1');

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting)
        ->and(containersOf($due))->toBe(['yak-base-v15']);
});

test('knows the base image by its container, whatever its source is', function (): void {
    templateCopies()->sync('runner-1');
    config()->set('yak.sandbox.base_template', 'yak-tpl-custom');
    templateCopies()->sync('runner-1');

    $base = SandboxTemplateCopy::query()->sole();

    expect($base->status)->toBe(TemplateCopyStatus::Deleting);

    $base->delete();
    $due = templateCopies()->sync('runner-1');

    expect(containersOf($due))->toBe(['yak-base-v15'])
        ->and(templateCopies()->sync('runner-1'))->toHaveCount(1)
        ->and(SandboxTemplateCopy::query()->sole()->status)->toBe(TemplateCopyStatus::Pending);
});

test('does not offer a row whose repository changed while it was made', function (array $change): void {
    $repository = repositoryWithTemplate();
    SandboxTemplateCopy::created(function (SandboxTemplateCopy $copy) use ($repository, $change): void {
        if ($copy->repository_id === $repository->id) {
            Repository::query()->whereKey($repository->id)->update($change);
        }
    });

    $due = templateCopies()->sync('runner-1');

    expect(containersOf($due))->toBe(['yak-base-v15'])
        ->and(SandboxTemplateCopy::query()->where('repository_id', $repository->id)->sole()->status)->toBe(TemplateCopyStatus::Deleting);
})->with([
    'another snapshot' => [['sandbox_snapshot' => null]],
    'no longer up to date' => [['sandbox_base_version' => 1]],
]);

test('says from fresh state whether a copy is still wanted', function (Closure $change): void {
    $repository = repositoryWithTemplate();
    $copy = copyOf($repository, status: TemplateCopyStatus::Copying);

    expect(templateCopies()->isStillWanted($copy))->toBeTrue();

    $change($repository->fresh());

    expect(templateCopies()->isStillWanted($copy))->toBeFalse();
})->with([
    'new version' => [fn (Repository $repository) => $repository->update(['sandbox_snapshot' => 'yak-tpl-app/ready-v2'])],
    'public' => [fn (Repository $repository) => $repository->update(['github_visibility' => GitHubVisibility::Public])],
    'inactive' => [fn (Repository $repository) => $repository->update(['is_active' => false])],
    'deleted' => [fn (Repository $repository) => $repository->delete()],
    'shared snapshot' => [fn () => repositoryWithTemplate('twin', 1, ['sandbox_snapshot' => 'yak-tpl-app/ready-v1'])],
]);

test('says whether a base image copy is still wanted', function (): void {
    [$base] = templateCopies()->sync('runner-1');

    expect(templateCopies()->isStillWanted($base))->toBeTrue();

    config()->set('yak.sandbox.base_version', 16);

    expect(templateCopies()->isStillWanted($base))->toBeFalse();
});

test('does not offer a stuck copy again right after it was queued', function (): void {
    $copy = copyOf(repositoryWithTemplate(), status: TemplateCopyStatus::Copying, attributes: ['started_at' => now()->subMinutes(30), 'last_attempt_at' => now()->subMinute()]);

    expect(containersOf(templateCopies()->sync('runner-1')))->not->toContain($copy->container);
});

test('gives the ready copy of a runner as the source of a sandbox', function (): void {
    $repository = repositoryWithTemplate();
    copyOf($repository);

    expect(templateCopies()->sourceFor($repository, 'runner-1'))->toBe("runner-1:yak-tpl-app-r{$repository->id}-v1/ready")
        ->and(templateCopies()->sourceFor($repository, 'runner-2'))->toBeNull();
});

test('gives no source for a copy that is not usable', function (Closure $arrange): void {
    $repository = repositoryWithTemplate();
    $arrange($repository);

    expect(templateCopies()->sourceFor($repository, 'runner-1'))->toBeNull();
})->with([
    'no row' => [fn () => null],
    'pending' => [fn (Repository $repository) => copyOf($repository, status: TemplateCopyStatus::Pending)],
    'failed' => [fn (Repository $repository) => copyOf($repository, status: TemplateCopyStatus::Failed)],
    'deleting' => [fn (Repository $repository) => copyOf($repository, status: TemplateCopyStatus::Deleting)],
    'replaced' => [fn (Repository $repository) => copyOf($repository, attributes: ['replaced_at' => now()])],
    'another repository' => [fn () => copyOf(repositoryWithTemplate('other'))],
    'another version' => [fn (Repository $repository) => copyOf($repository, 2)],
    'out of date template' => [function (Repository $repository): void {
        copyOf($repository);
        config()->set('yak.sandbox.base_version', 16);
    }],
]);

test('reads the repository again, as it can become public after it was loaded', function (): void {
    $repository = repositoryWithTemplate();
    copyOf($repository);

    Repository::query()->withoutVisibilityScope()->whereKey($repository->id)->update(['github_visibility' => GitHubVisibility::Public]);

    expect(templateCopies()->sourceFor($repository, 'runner-1'))->toBeNull();
});
