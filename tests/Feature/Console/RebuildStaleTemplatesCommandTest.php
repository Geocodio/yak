<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    Process::fake(['*' => Process::result('')]);
});

function staleRepository(string $slug, ?string $lastUsed): Repository
{
    $repository = Repository::factory()->create(['slug' => $slug, 'sandbox_base_version' => (int) config('yak.sandbox.base_version') - 1]);

    if ($lastUsed !== null) {
        YakTask::factory()->create(['repo' => $slug, 'created_at' => now()->modify($lastUsed)]);
    }

    return $repository;
}

function setupTasksFor(string $slug): int
{
    return YakTask::withoutGlobalScopes()->where('repo', $slug)->where('mode', TaskMode::Setup)->count();
}

it('rebuilds the most recently used stale templates, up to the free setup slots', function (): void {
    Repository::factory()->create(['slug' => 'acme/current']);
    staleRepository('acme/recent', '-1 hour');
    staleRepository('acme/older', '-5 days');
    staleRepository('acme/never', null);
    staleRepository('acme/inactive', '-1 minute')->update(['is_active' => false]);
    staleRepository('acme/busy', '-2 days');
    YakTask::factory()->create(['repo' => 'acme/busy', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Running]);

    $this->artisan('yak:rebuild-stale-templates', ['--max-running' => 3])->assertSuccessful();

    expect(setupTasksFor('acme/recent'))->toBe(1)
        ->and(setupTasksFor('acme/busy'))->toBe(1)
        ->and(setupTasksFor('acme/older'))->toBe(1)
        ->and(setupTasksFor('acme/never'))->toBe(0)
        ->and(setupTasksFor('acme/inactive'))->toBe(0)
        ->and(setupTasksFor('acme/current'))->toBe(0)
        ->and(Repository::where('slug', 'acme/recent')->value('sandbox_snapshot'))->toBeEmpty();

    Queue::assertPushed(SetupYakJob::class, 2);
});

it('starts nothing while the setup slots are full', function (): void {
    staleRepository('acme/recent', '-1 hour');
    YakTask::factory()->count(2)->create(['repo' => 'acme/other', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Running]);

    $this->artisan('yak:rebuild-stale-templates')->assertSuccessful();

    expect(setupTasksFor('acme/recent'))->toBe(0);
    Queue::assertNotPushed(SetupYakJob::class);
});

it('stops while a setup failed in the last hour, so a broken yak-base does not tear down every template', function (): void {
    staleRepository('acme/recent', '-1 hour');
    YakTask::factory()->create(['repo' => 'acme/other', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Failed, 'updated_at' => now()->subMinutes(20)]);

    $this->artisan('yak:rebuild-stale-templates')->assertSuccessful();

    expect(setupTasksFor('acme/recent'))->toBe(0);

    $this->travel(2)->hours();
    $this->artisan('yak:rebuild-stale-templates')->assertSuccessful();

    expect(setupTasksFor('acme/recent'))->toBe(1);
});
