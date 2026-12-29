<?php

use App\Enums\AutomationEventKind;
use App\Enums\RepositoryEntry;
use App\Enums\RepositoryMode;
use App\Jobs\Automations\TellAutomationCreatorJob;
use App\Jobs\ResolveEventPathsJob;
use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationEvents;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        Queue::fake();
        Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    };
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        foreach ([RepositoryPeople::class] as $class) {
            app()->forgetInstance($class);
        }
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

function eventsAreaListener(array $trigger = [], array $attributes = []): Automation
{
    return Automation::factory()->active()->event()->create([
        'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'each', ...$trigger],
        'repository_mode' => RepositoryMode::All,
        ...$attributes,
    ]);
}

/** @return array<string, mixed> */
function eventsAreaMerged(array $over = []): array
{
    return ['number' => 7, 'author' => 'ada', 'labels' => ['bug'], 'paths' => ['app/Billing/Invoice.php'], ...$over];
}

function eventsAreaRecord(array $payload, string $key = 'pr-7', mixed ...$more): int
{
    return app(AutomationEvents::class)->record(AutomationEventKind::PullRequestMerged, 'acme/app', $payload, $key, ...$more);
}

it('keeps an event for the automations whose filters and repository scope match, once per key', function (): void {
    (function (): void {
        $everything = eventsAreaListener();
        $labels = eventsAreaListener(['filters' => ['labels' => ['Bug']]]);
        $billing = eventsAreaListener(['filters' => ['paths' => ['app/Billing/*']]]);
        $list = eventsAreaListener(attributes: ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/other', 'acme/app']]);
        eventsAreaListener(['filters' => ['authors' => ['grace']]]);
        eventsAreaListener(['filters' => ['paths' => ['docs/*']]]);
        eventsAreaListener(attributes: ['repository_mode' => RepositoryMode::One, 'repositories' => ['acme/other']]);
        eventsAreaListener(['kinds' => ['pull_request.closed_unmerged']]);
        eventsAreaListener(attributes: ['is_active' => false]);
        Automation::factory()->active()->create(['event_trigger' => ['kinds' => ['pull_request.merged']], 'repository_mode' => RepositoryMode::All]);

        expect(eventsAreaRecord(eventsAreaMerged()))->toBe(4)
            ->and(eventsAreaRecord(eventsAreaMerged()))->toBe(0)
            ->and(AutomationEvent::query()->orderBy('automation_id')->pluck('automation_id')->all())->toBe([$everything->id, $labels->id, $billing->id, $list->id]);

        $event = $everything->events()->sole();
        expect($event->dedupe_key)->toBe(sha1('pull_request.merged|pr-7'))
            ->and($event->repository)->toBe('acme/app')
            ->and($event->trigger_depth)->toBe(0)
            ->and($event->origin_automation_id)->toBeNull()
            ->and($event->origin_chain)->toBeNull();

        expect(eventsAreaRecord(eventsAreaMerged(['number' => 8]), 'pr-8'))->toBe(4)
            ->and($everything->events()->count())->toBe(2);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $tests = eventsAreaListener(['kinds' => ['ci.failed_default_branch'], 'filters' => ['jobs' => ['tests']]]);
        eventsAreaListener(['kinds' => ['ci.failed_default_branch'], 'filters' => ['jobs' => ['lint']]]);

        app(AutomationEvents::class)->record(AutomationEventKind::CiFailedDefaultBranch, 'acme/app', ['job' => 'Tests'], 'job-1');

        expect(AutomationEvent::query()->pluck('automation_id')->all())->toBe([$tests->id]);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        Repository::factory()->create(['slug' => 'acme/off', 'is_active' => false]);
        $automation = eventsAreaListener();
        $cases = [
            'all, a repository that is on' => [RepositoryMode::All, [], null, 'acme/app', true],
            'all, a repository that is off' => [RepositoryMode::All, [], null, 'acme/off', false],
            'all, a repository Yak does not know' => [RepositoryMode::All, [], null, 'acme/unknown', false],
            'all, no repository' => [RepositoryMode::All, [], null, null, true],
            'all, the workspace' => [RepositoryMode::All, [], null, Repository::WORKSPACE_SLUG, true],
            'an empty list listens nowhere' => [RepositoryMode::List, [], null, 'acme/app', false],
            'one without any repository takes all' => [RepositoryMode::One, [], null, 'acme/app', true],
            'one with its own repository' => [RepositoryMode::One, [], 'acme/app', 'acme/app', true],
            'one with another repository' => [RepositoryMode::One, [], 'acme/app', 'acme/other', false],
            'one, event without repository' => [RepositoryMode::One, [], 'acme/app', null, false],
        ];

        foreach ($cases as $case => [$mode, $repositories, $own, $event, $matches]) {
            $automation->forceFill(['repository_mode' => $mode, 'repositories' => $repositories, 'repository' => $own]);

            expect(app(AutomationEvents::class)->matches($automation, AutomationEventKind::PullRequestMerged, $event, eventsAreaMerged()))->toBe($matches, $case);
        }
    })->call($this);

    foreach ([
        'not read yet' => [RepositoryEntry::NotReadYet, true],
        'read, not allowed' => [collect(RepositoryEntry::cases())->first(fn (RepositoryEntry $case): bool => $case !== RepositoryEntry::NotReadYet), false],
    ] as $row) {
        ($this->nextScenario)();
        (function (RepositoryEntry $entry, bool $matches): void {
            $people = Mockery::mock(RepositoryPeople::class);
            $people->shouldReceive('canSeeSlug')->andReturnFalse();
            $people->shouldReceive('entry')->andReturn($entry);
            app()->instance(RepositoryPeople::class, $people);
            $automation = eventsAreaListener(attributes: ['created_by_user_id' => User::factory()->create()->id]);

            expect(app(AutomationEvents::class)->matches($automation, AutomationEventKind::PullRequestMerged, 'acme/app', eventsAreaMerged()))->toBe($matches);
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }

    ($this->nextScenario)();
    (function (): void {
        $billing = eventsAreaListener(['filters' => ['paths' => ['app/Billing/*']]]);
        $paths = [...array_map(fn (int $number): string => "docs/page-{$number}.md", range(1, 150)), 'app/Billing/Invoice.php'];

        expect(eventsAreaRecord(eventsAreaMerged(['paths' => $paths])))->toBe(1)
            ->and($billing->events()->sole()->payload['paths'])->toHaveCount(100);
    })->call($this);
});

it('never wakes the automation or chain that caused the event, and stops a chain that is too deep', function (): void {
    (function (): void {
        $origin = eventsAreaListener();
        $other = eventsAreaListener();

        expect(eventsAreaRecord(eventsAreaMerged(), originAutomationId: $origin->id))->toBe(1)
            ->and($origin->events()->count())->toBe(0)
            ->and($origin->refresh()->events_dropped)->toBe(0)
            ->and($other->events()->sole()->origin_automation_id)->toBe($origin->id)
            ->and($other->events()->sole()->origin_chain)->toBe([$origin->id]);
        Queue::assertNotPushed(TellAutomationCreatorJob::class);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = eventsAreaListener();

        expect(eventsAreaRecord(eventsAreaMerged(), originAutomationId: 999, triggerDepth: 2))->toBe(1)
            ->and(eventsAreaRecord(eventsAreaMerged(), 'pr-8', originAutomationId: 999, triggerDepth: 3))->toBe(0)
            ->and(eventsAreaRecord(eventsAreaMerged(), 'pr-9', originAutomationId: 999, triggerDepth: 3))->toBe(0)
            ->and($automation->events()->sole()->trigger_depth)->toBe(2)
            ->and($automation->refresh()->events_dropped)->toBe(2);
        Queue::assertPushed(TellAutomationCreatorJob::class, 1);
        Queue::assertPushed(TellAutomationCreatorJob::class, fn (TellAutomationCreatorJob $job): bool => $job->automationId === $automation->id && str_contains($job->sentence, 'the 4th automation in a row'));

        $this->travel(25)->hours();
        eventsAreaRecord(eventsAreaMerged(), 'pr-10', originAutomationId: 999, triggerDepth: 3);
        Queue::assertPushed(TellAutomationCreatorJob::class, 2);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $first = eventsAreaListener();
        $second = eventsAreaListener();
        $third = eventsAreaListener();

        expect(eventsAreaRecord(eventsAreaMerged(), originAutomationId: $second->id, triggerDepth: 2, originChain: [$first->id, $second->id]))->toBe(1);
        // The owner hears of the loop at the first refusal, not only at a later one.
        Queue::assertPushed(TellAutomationCreatorJob::class, 1);

        expect(eventsAreaRecord(eventsAreaMerged(), 'pr-8', originAutomationId: $second->id, originChain: [$first->id]))->toBe(1)
            ->and($third->events()->orderBy('id')->first()->origin_chain)->toBe([$first->id, $second->id])
            ->and($first->events()->count())->toBe(0)
            ->and($first->refresh()->events_dropped)->toBe(2)
            ->and($second->refresh()->events_dropped)->toBe(0);
        Queue::assertPushed(TellAutomationCreatorJob::class, 1);
        Queue::assertPushed(TellAutomationCreatorJob::class, fn (TellAutomationCreatorJob $job): bool => $job->automationId === $first->id && str_contains($job->sentence, 'stopped the loop'));
    })->call($this);
});

it('cuts long outside text, asks a job for pull request files and counts what was dropped', function (): void {
    (function (): void {
        $automation = eventsAreaListener(['kinds' => ['issue.opened']]);

        app(AutomationEvents::class)->record(AutomationEventKind::IssueOpened, 'acme/app', ['body' => str_repeat('x', 5000), 'title' => str_repeat('y', 1000), 'labels' => array_fill(0, 101, 'a'), 'nested' => ['deep' => ['text' => str_repeat('z', 1001)], 'count' => 5000]], 'issue-1');

        $payload = $automation->events()->sole()->payload;
        expect($payload['body'])->toBe(str_repeat('x', 1000) . '...')
            ->and($payload['title'])->toBe(str_repeat('y', 1000))
            ->and($payload['labels'])->toHaveCount(100)
            ->and($payload['nested'])->toBe(['deep' => ['text' => str_repeat('z', 1000) . '...'], 'count' => 5000]);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $kinds = [AutomationEventKind::PullRequestMerged, AutomationEventKind::PullRequestClosedUnmerged, AutomationEventKind::PullRequestOpened, AutomationEventKind::PullRequestChangesRequested, AutomationEventKind::PullRequestReviewSubmitted];
        eventsAreaListener(['kinds' => array_column($kinds, 'value'), 'filters' => ['paths' => ['app/*']]]);

        foreach ($kinds as $kind) {
            expect(app(AutomationEvents::class)->record($kind, 'acme/app', ['number' => 7], 'pr-7'))->toBe(0);
        }

        expect(AutomationEvent::query()->count())->toBe(0)
            ->and(Queue::pushed(ResolveEventPathsJob::class)->pluck('kind')->all())->toBe(array_column($kinds, 'value'));
        Queue::assertPushedOn('yak-poll', ResolveEventPathsJob::class);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        eventsAreaListener(['kinds' => ['issue.opened'], 'filters' => ['paths' => ['app/*']]]);

        expect(app(AutomationEvents::class)->record(AutomationEventKind::IssueOpened, 'acme/app', ['number' => 7], 'issue-7'))->toBe(0);
        Queue::assertNothingPushed();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = eventsAreaListener();
        $this->travelTo(now()->setDate(2027, 3, 1)->setTime(10, 0));
        AutomationEvents::countDropped($automation->id, 2);
        AutomationEvents::countDropped($automation->id, 0);
        AutomationEvents::countDropped($automation->id, -1);

        expect($automation->refresh()->events_dropped)->toBe(2)
            ->and(AutomationEvents::droppedSince($automation->id, now()->subHour()))->toBe(2)
            ->and(AutomationEvents::droppedSince($automation->id, now()))->toBe(0);

        $this->travelTo(now()->setDate(2027, 3, 2)->setTime(8, 0));
        expect(AutomationEvents::droppedSince($automation->id, now()->subDay()))->toBe(2);

        $this->travelTo(now()->setDate(2027, 3, 3)->setTime(8, 0));
        expect(AutomationEvents::droppedSince($automation->id, now()->subDay()))->toBe(0);
    })->call($this);
});
