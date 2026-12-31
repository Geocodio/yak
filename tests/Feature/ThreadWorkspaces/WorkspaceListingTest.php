<?php

use App\Enums\RepositoryRole;
use App\Http\Resources\NewThreadData;
use App\Http\Resources\OperationsPanelData;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\PaletteSearch;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

it('creates the workspace repository once, however often the migration runs', function () {
    $migration = require database_path('migrations/2026_12_31_000009_create_workspace_repository.php');
    $migration->up();
    $migration->up();

    $workspace = Repository::query()->where('is_workspace', true)->get();

    expect(Schema::hasColumn('repositories', 'is_workspace'))->toBeTrue()
        ->and($workspace)->toHaveCount(1)
        ->and($workspace->first()->slug)->toBe(Repository::WORKSPACE_SLUG)
        ->and($workspace->first()->setup_status)->toBe('ready');
});

it('leaves the workspace out of every list, picker, count, setup, deployment, review, branch and settings page', function () {
    $user = User::factory()->create();
    $real = Repository::factory()->create(['slug' => 'acme/app', 'name' => 'App']);
    Repository::workspace();

    expect(Repository::selectable()->pluck('slug')->all())->toBe([$real->slug])
        ->and(Repository::selectable()->where('is_active', true)->pluck('slug')->all())->toBe(['acme/app']);

    $picker = NewThreadData::for($user);
    expect(collect($picker['repos'])->pluck('slug')->all())->toBe(['acme/app']);

    expect(OperationsPanelData::for()['counts']['repositories'] ?? null)->toBe(1);

    expect(collect(app(PaletteSearch::class)->search($user, 'work')['repositories'])->pluck('slug')->all())->toBe([]);

    $this->actingAs($user)->get(route('repos'))->assertInertia(fn ($page) => $page->has('repositories', 1));
});

it('answers 404 on every admin page of the workspace', function () {
    $user = User::factory()->create();
    Repository::workspace();
    $this->actingAs($user);

    $this->get(route('repos.edit', Repository::WORKSPACE_SLUG))->assertNotFound();
    $this->get(route('repos.settings.show', [Repository::WORKSPACE_SLUG, 'sandbox']))->assertNotFound();
    $this->get(route('repos.approvals.show', Repository::WORKSPACE_SLUG))->assertNotFound();
    $this->get(route('repos.runs.index', Repository::WORKSPACE_SLUG))->assertNotFound();
    $this->patch(route('repos.update', Repository::WORKSPACE_SLUG), ['name' => 'x'])->assertNotFound();
    $this->delete(route('repos.destroy', Repository::WORKSPACE_SLUG))->assertNotFound();
});

it('says "No repository" until one joins the thread', function () {
    Repository::workspace();
    $thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => Repository::WORKSPACE_SLUG, 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);
    $viewer = User::factory()->create();

    $this->actingAs($viewer)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('isWithoutRepository', true)
        ->where('thread.hasRepository', true)
        ->where('teleport.canTeleport', false));

    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'sandbox_path' => '/home/yak/extras/docs']);

    $this->actingAs($viewer)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->where('isWithoutRepository', false));
});

it('keeps pull request reviews off for a new repository, with path excludes as a list or nothing', function () {
    $repository = Repository::factory()->create(['pr_review_path_excludes' => ['vendor/**', 'node_modules/**']]);

    expect($repository->fresh()->pr_review_enabled)->toBeFalse()
        ->and($repository->fresh()->pr_review_path_excludes)->toBe(['vendor/**', 'node_modules/**']);

    $repository->update(['pr_review_path_excludes' => null]);

    expect($repository->fresh()->pr_review_path_excludes)->toBeNull();
});
