<?php

use App\Channels\GitHub\AppService;
use App\Enums\RepositoryMode;
use App\Jobs\ResolveEventPathsJob;
use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\Repository;
use App\Services\Automations\AutomationEvents;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
        config()->set('yak.channels.github.installation_id', 5);
    };
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

function eventsAreaPathJob(int $automationId, string $repository = 'acme/app'): ResolveEventPathsJob
{
    return new ResolveEventPathsJob($automationId, 'pull_request.merged', $repository, ['number' => 7], 'pr-7', 3, 1, [3]);
}

function eventsAreaPathListener(string $glob): Automation
{
    return Automation::factory()->active()->event()->create(['repository_mode' => RepositoryMode::All, 'event_trigger' => ['kinds' => ['pull_request.merged'], 'filters' => ['paths' => [$glob]]]]);
}

it('asks GitHub once for all automations and does nothing for what is gone or off', function (): void {
    (function (): void {
        $billing = eventsAreaPathListener('app/Billing/*');
        $docs = eventsAreaPathListener('docs/*');
        $files = [['filename' => 'app/Billing/Invoice.php'], ...array_map(fn (int $number): array => ['filename' => "app/Billing/{$number}.php"], range(1, 300))];
        $github = Mockery::mock(AppService::class);
        $github->shouldReceive('listPullRequestFilesOrFail')->once()->with(5, 'acme/app', 7)->andReturn($files);

        foreach ([$billing, $docs] as $automation) {
            eventsAreaPathJob($automation->id)->handle($github, app(AutomationEvents::class));
        }

        $event = AutomationEvent::query()->sole();
        expect($event->automation_id)->toBe($billing->id)
            ->and($event->payload['paths'])->toHaveCount(300)
            ->and($event->payload['paths'][0])->toBe('app/Billing/Invoice.php')
            ->and($event->trigger_depth)->toBe(1)
            ->and($event->origin_automation_id)->toBe(3)
            ->and($event->origin_chain)->toBe([3])
            ->and($event->dedupe_key)->toBe(sha1('pull_request.merged|pr-7'));
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $off = eventsAreaPathListener('*');
        $off->update(['is_active' => false]);
        $on = eventsAreaPathListener('*');
        $github = Mockery::mock(AppService::class);
        $github->shouldNotReceive('listPullRequestFilesOrFail');

        foreach ([eventsAreaPathJob($off->id), eventsAreaPathJob(999999), eventsAreaPathJob($on->id, 'acme/unknown')] as $job) {
            $job->handle($github, app(AutomationEvents::class));
        }

        expect(AutomationEvent::query()->count())->toBe(0)
            ->and(eventsAreaPathJob($on->id)->tries)->toBe(3)
            ->and(eventsAreaPathJob($on->id)->backoff())->toBe([30, 120]);
    })->call($this);
});
