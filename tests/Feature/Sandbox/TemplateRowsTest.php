<?php

use App\Enums\GitHubVisibility;
use App\Enums\TemplateCopyStatus;
use App\Models\Repository;
use App\Models\SandboxTemplateCopy;
use App\Services\Sandboxes\TemplateCopies;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    config()->set('yak.sandbox.base_version', 15);
    config()->set('yak.sandbox.base_extras_hash', '');
});

function copies(): TemplateCopies
{
    return app(TemplateCopies::class);
}

function templatedRepository(string $slug = 'app', int $version = 1, array $attributes = []): Repository
{
    return Repository::factory()->create(['slug' => $slug, 'sandbox_snapshot' => "yak-tpl-{$slug}/ready-v{$version}", ...$attributes]);
}

function copyRow(Repository $repository, int $version = 1, TemplateCopyStatus $status = TemplateCopyStatus::Ready, array $attributes = []): SandboxTemplateCopy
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

/** @return list<string> */
function dueContainers(string $server = 'runner-1'): array
{
    return collect(copies()->sync($server))->pluck('container')->sort()->values()->all();
}

test('a runner gets one pending row for the base image and one for each current template', function (): void {
    config()->set('yak.sandbox.base_extras_hash', '0123456789ab');
    $repository = templatedRepository('app', 12, ['sandbox_base_extras_hash' => '0123456789ab']);

    expect(dueContainers('local'))->toBe([])
        ->and(SandboxTemplateCopy::query()->count())->toBe(0)
        ->and(dueContainers())->toBe(['yak-base-v15-0123456789ab', "yak-tpl-app-r{$repository->id}-v12"]);

    $this->assertDatabaseHas('sandbox_template_copies', ['server' => 'runner-1', 'repository_id' => null, 'source' => 'yak-base/ready', 'version' => '15-0123456789ab', 'status' => 'pending']);
    $this->assertDatabaseHas('sandbox_template_copies', ['server' => 'runner-1', 'repository_id' => $repository->id, 'source' => 'yak-tpl-app/ready-v12', 'version' => '12', 'status' => 'pending']);

    copies()->sync('runner-1');
    expect(SandboxTemplateCopy::query()->count())->toBe(2);
});

test('a renamed repository keeps its template, and two repositories with one template name get their own containers', function (): void {
    $renamed = templatedRepository('old-name');
    $renamed->update(['slug' => 'new-name']);
    $first = templatedRepository('a/b', 1, ['sandbox_snapshot' => 'yak-tpl-a-b/ready-v1']);
    $second = templatedRepository('a-b', 2);

    expect(dueContainers())->toBe([
        'yak-base-v15', "yak-tpl-a-b-r{$first->id}-v1", "yak-tpl-a-b-r{$second->id}-v2", "yak-tpl-old-name-r{$renamed->id}-v1",
    ]);
});

test('the workspace, a repository without a template and a snapshot without a version get no row, and the last is logged once', function (): void {
    Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once();
    Repository::workspace()->update(['sandbox_snapshot' => 'yak-tpl-workspace/ready-v1', 'sandbox_base_version' => 15]);
    Repository::factory()->pendingSetup()->create();
    templatedRepository('legacy', 1, ['sandbox_snapshot' => 'yak-tpl-legacy/ready']);

    copies()->sync('runner-1');
    copies()->sync('runner-1');

    expect(SandboxTemplateCopy::query()->pluck('container')->all())->toBe(['yak-base-v15']);
});

test('the copy of a repository that may not be copied any more is deleted', function (Closure $change): void {
    $repository = templatedRepository();
    $copy = copyRow($repository);
    $change($repository);

    expect(dueContainers())->not->toContain($copy->container)
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
})->with([
    'public with a template that had private access' => [fn (Repository $repository) => $repository->update(['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => false])],
    'inactive' => [fn (Repository $repository) => $repository->update(['is_active' => false])],
]);

test('a deleted repository loses its copies, also when its name comes back', function (): void {
    $repository = templatedRepository();
    $copy = copyRow($repository);
    $repository->delete();

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting);

    $copy->update(['status' => TemplateCopyStatus::Ready, 'repository_id' => null]);
    $returned = templatedRepository();

    expect(dueContainers())->toBe(['yak-base-v15', "yak-tpl-app-r{$returned->id}-v1"])
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
});

test('repositories that share one snapshot are not copied, and that is logged once', function (): void {
    Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once();
    $renamed = templatedRepository();
    $copy = copyRow($renamed);
    $renamed->update(['slug' => 'app-renamed']);
    templatedRepository('app', 1, ['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => true]);

    copies()->sync('runner-1');

    expect(dueContainers())->toBe(['yak-base-v15'])
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
});

test('a row is offered again only when it is due', function (): void {
    $copy = copyRow(templatedRepository());

    foreach ([
        // status, last attempt, start: minutes ago
        'pending, never tried' => [TemplateCopyStatus::Pending, null, null, true],
        'pending, just tried' => [TemplateCopyStatus::Pending, 19, null, false],
        'pending, tried long ago' => [TemplateCopyStatus::Pending, 21, null, true],
        'copying' => [TemplateCopyStatus::Copying, null, 19, false],
        'copying, stuck' => [TemplateCopyStatus::Copying, null, 21, true],
        'copying, stuck and just queued again' => [TemplateCopyStatus::Copying, 1, 30, false],
        'failed' => [TemplateCopyStatus::Failed, 59, null, false],
        'failed an hour ago' => [TemplateCopyStatus::Failed, 61, null, true],
        'ready' => [TemplateCopyStatus::Ready, 120, null, false],
        'deleting' => [TemplateCopyStatus::Deleting, 120, null, false],
    ] as $case => [$status, $attempted, $started, $isDue]) {
        $copy->update([
            'status' => $status,
            'last_attempt_at' => $attempted === null ? null : now()->subMinutes($attempted),
            'started_at' => $started === null ? null : now()->subMinutes($started),
        ]);

        expect(in_array($copy->container, dueContainers(), true))->toBe($isDue, $case);
    }
});

test('an old version stays until ten minutes after the new one is ready', function (): void {
    $repository = templatedRepository('app', 2);
    $old = copyRow($repository, 1);
    $foreign = copyRow($repository, 2, attributes: ['source' => 'yak-tpl-other/ready-v2']);

    copies()->sync('runner-1');
    expect($old->refresh()->replaced_at)->toBeNull();
    $foreign->delete();

    copies()->sync('runner-1');
    expect($old->refresh())->status->toBe(TemplateCopyStatus::Ready)->replaced_at->toBeNull();

    SandboxTemplateCopy::query()->where('container', "yak-tpl-app-r{$repository->id}-v2")->update(['status' => TemplateCopyStatus::Ready]);
    copies()->sync('runner-1');
    expect($old->refresh())->status->toBe(TemplateCopyStatus::Ready)->replaced_at->not->toBeNull();

    $this->travel(9)->minutes();
    copies()->sync('runner-1');
    expect($old->refresh()->status)->toBe(TemplateCopyStatus::Ready);

    $this->travel(1)->minutes();
    copies()->sync('runner-1');
    expect($old->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
});

test('a replaced copy that is current again is no longer replaced', function (): void {
    $copy = copyRow(templatedRepository(), attributes: ['replaced_at' => now()->subHour()]);

    copies()->sync('runner-1');

    expect($copy->refresh())->status->toBe(TemplateCopyStatus::Ready)->replaced_at->toBeNull();
});

test('an old version that never became ready is deleted, unless its copy still runs', function (TemplateCopyStatus $status, int $startedMinutesAgo, TemplateCopyStatus $expected): void {
    $old = copyRow(templatedRepository('app', 2), 1, $status, ['started_at' => now()->subMinutes($startedMinutesAgo)]);

    copies()->sync('runner-1');

    expect($old->refresh()->status)->toBe($expected);
})->with([
    'pending' => [TemplateCopyStatus::Pending, 0, TemplateCopyStatus::Deleting],
    'failed' => [TemplateCopyStatus::Failed, 0, TemplateCopyStatus::Deleting],
    'still copying' => [TemplateCopyStatus::Copying, 1, TemplateCopyStatus::Copying],
    'stuck copying' => [TemplateCopyStatus::Copying, 21, TemplateCopyStatus::Deleting],
]);

test('a row of the wanted container with another owner or source is deleted', function (string $column, Closure $value): void {
    $repository = templatedRepository();
    $copy = copyRow($repository, attributes: [$column => $value()]);

    expect(dueContainers())->toBe(['yak-base-v15'])
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
})->with([
    'another owner' => ['repository_id', fn () => Repository::factory()->pendingSetup()->create()->id],
    'another source' => ['source', fn () => 'yak-tpl-other/ready-v1'],
]);

test('the base image is known by its container: replaced after ten minutes, deleted on another source and made anew', function (): void {
    copies()->sync('runner-1');
    config()->set('yak.sandbox.base_template', 'yak-tpl-custom');
    copies()->sync('runner-1');
    $base = SandboxTemplateCopy::query()->sole();

    expect($base->status)->toBe(TemplateCopyStatus::Deleting);

    $base->delete();
    expect(dueContainers())->toBe(['yak-base-v15']);

    SandboxTemplateCopy::query()->update(['status' => TemplateCopyStatus::Ready]);
    config()->set('yak.sandbox.base_version', 16);
    copies()->sync('runner-1');
    SandboxTemplateCopy::query()->update(['status' => TemplateCopyStatus::Ready]);
    copies()->sync('runner-1');
    $this->travel(10)->minutes();
    copies()->sync('runner-1');

    expect(copies()->deletable('runner-1')->pluck('container')->all())->toBe(['yak-base-v15']);
});

test('a row whose repository changed while it was made is not offered', function (array $change): void {
    $repository = templatedRepository();
    SandboxTemplateCopy::created(function (SandboxTemplateCopy $copy) use ($repository, $change): void {
        if ($copy->repository_id === $repository->id) {
            Repository::query()->whereKey($repository->id)->update($change);
        }
    });

    expect(dueContainers())->toBe(['yak-base-v15'])
        ->and(SandboxTemplateCopy::query()->where('repository_id', $repository->id)->sole()->status)->toBe(TemplateCopyStatus::Deleting);
})->with([
    'another snapshot' => [['sandbox_snapshot' => null]],
    'no longer up to date' => [['sandbox_base_version' => 1]],
]);

test('a revoke covers every copy of one repository on every server, and a revoked row cannot become ready', function (): void {
    $repository = templatedRepository();
    copyRow($repository);
    $running = copyRow($repository, status: TemplateCopyStatus::Copying, attributes: ['server' => 'runner-2']);
    $other = copyRow(templatedRepository('other'));

    copies()->revoke($repository);

    expect(copies()->deletable('runner-1'))->toHaveCount(1)
        ->and(copies()->deletable('runner-2'))->toHaveCount(1)
        ->and($other->refresh()->status)->toBe(TemplateCopyStatus::Ready)
        ->and($running->updateIfStatus(TemplateCopyStatus::Copying, ['status' => TemplateCopyStatus::Ready]))->toBeFalse()
        ->and($running->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
});

test('a copy is wanted only while the repository, read now, still has that template', function (Closure $change): void {
    $repository = templatedRepository();
    $copy = copyRow($repository, status: TemplateCopyStatus::Copying);

    expect(copies()->isStillWanted($copy))->toBeTrue();

    $change($repository->fresh());

    expect(copies()->isStillWanted($copy))->toBeFalse();
})->with([
    'new version' => [fn (Repository $repository) => $repository->update(['sandbox_snapshot' => 'yak-tpl-app/ready-v2'])],
    'public' => [fn (Repository $repository) => $repository->update(['github_visibility' => GitHubVisibility::Public])],
    'inactive' => [fn (Repository $repository) => $repository->update(['is_active' => false])],
    'deleted' => [fn (Repository $repository) => $repository->delete()],
    'shared snapshot' => [fn () => templatedRepository('twin', 1, ['sandbox_snapshot' => 'yak-tpl-app/ready-v1'])],
]);

test('a base image copy is wanted only while the settings name its version', function (): void {
    [$base] = copies()->sync('runner-1');

    expect(copies()->isStillWanted($base))->toBeTrue();

    config()->set('yak.sandbox.base_version', 16);

    expect(copies()->isStillWanted($base))->toBeFalse();
});

test('a sandbox on a runner starts from its ready copy', function (): void {
    $repository = templatedRepository();
    copyRow($repository);

    expect(copies()->sourceFor($repository, 'runner-1'))->toBe("runner-1:yak-tpl-app-r{$repository->id}-v1/ready")
        ->and(copies()->sourceFor($repository, 'runner-2'))->toBeNull();

    // The repository is read again: it can turn public after the caller loaded it.
    Repository::query()->withoutVisibilityScope()->whereKey($repository->id)->update(['github_visibility' => GitHubVisibility::Public]);

    expect(copies()->sourceFor($repository, 'runner-1'))->toBeNull();
});

test('a copy that is not usable gives no source', function (Closure $arrange): void {
    $repository = templatedRepository();
    $arrange($repository);

    expect(copies()->sourceFor($repository, 'runner-1'))->toBeNull();
})->with([
    'pending' => [fn (Repository $repository) => copyRow($repository, status: TemplateCopyStatus::Pending)],
    'failed' => [fn (Repository $repository) => copyRow($repository, status: TemplateCopyStatus::Failed)],
    'deleting' => [fn (Repository $repository) => copyRow($repository, status: TemplateCopyStatus::Deleting)],
    'replaced' => [fn (Repository $repository) => copyRow($repository, attributes: ['replaced_at' => now()])],
    'another repository' => [fn () => copyRow(templatedRepository('other'))],
    'another version' => [fn (Repository $repository) => copyRow($repository, 2)],
    'out of date template' => [function (Repository $repository): void {
        copyRow($repository);
        config()->set('yak.sandbox.base_version', 16);
    }],
]);
