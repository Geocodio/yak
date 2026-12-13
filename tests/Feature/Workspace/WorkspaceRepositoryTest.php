<?php

use App\Http\Resources\NewThreadData;
use App\Http\Resources\OperationsPanelData;
use App\Models\Repository;
use App\Models\User;
use App\Services\PaletteSearch;
use Illuminate\Support\Facades\Schema;

it('the workspace repository exists once after the migration', function () {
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

    expect(OperationsPanelData::for($user)['counts']['repositories'] ?? null)->toBe(1);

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
