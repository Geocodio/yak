<?php

use App\Channels\GitHub\AppService;
use App\Enums\AutomationEventKind;
use App\Enums\RepositoryMode;
use App\Jobs\Automations\TellAutomationCreatorJob;
use App\Jobs\ResolveEventPathsJob;
use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationEvents;
use App\Services\Automations\AutomationNotice;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->notice = $this->mock(AutomationNotice::class);
    $this->events = app(AutomationEvents::class);
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    Repository::factory()->create(['slug' => 'acme/other', 'github_full_name' => 'acme/other']);
});

function listening(array $trigger = [], array $attributes = []): Automation
{
    return Automation::factory()->active()->event()->create([
        'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'each', ...$trigger],
        'created_by_user_id' => User::factory()->create()->id,
        ...$attributes,
    ]);
}

function merged(array $over = []): array
{
    return ['number' => 7, 'author' => 'ada', 'labels' => ['bug'], 'paths' => ['app/Billing/Invoice.php'], ...$over];
}

it('keeps an event for the automations whose kind, repository and filters match', function () {
    $everything = listening(attributes: ['repository_mode' => RepositoryMode::All]);
    $bugs = listening(['filters' => ['labels' => ['Bug']]], ['repository_mode' => RepositoryMode::All]);
    $grace = listening(['filters' => ['authors' => ['grace']]], ['repository_mode' => RepositoryMode::All]);
    $billing = listening(['filters' => ['paths' => ['app/Billing/*']]], ['repository_mode' => RepositoryMode::All]);
    $docs = listening(['filters' => ['paths' => ['docs/*']]], ['repository_mode' => RepositoryMode::All]);
    $other = listening(attributes: ['repository_mode' => RepositoryMode::One, 'repositories' => ['acme/other']]);
    $list = listening(attributes: ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/other', 'acme/app']]);
    $closedOnly = listening(['kinds' => ['pull_request.closed_unmerged']], ['repository_mode' => RepositoryMode::All]);

    expect($this->events->record(AutomationEventKind::PullRequestMerged, 'acme/app', merged(), 'pr-7'))->toBe(4);
    expect(AutomationEvent::query()->pluck('automation_id')->all())->toEqualCanonicalizing([$everything->id, $bugs->id, $billing->id, $list->id]);
});

it('skips off automations and other triggers, and matches jobs by name', function () {
    listening(attributes: ['is_active' => false]);
    Automation::factory()->active()->create(['event_trigger' => ['kinds' => ['ci.failed_default_branch']]]);
    $tests = listening(['kinds' => ['ci.failed_default_branch'], 'filters' => ['jobs' => ['tests']]]);
    $lint = listening(['kinds' => ['ci.failed_default_branch'], 'filters' => ['jobs' => ['lint']]]);

    $this->events->record(AutomationEventKind::CiFailedDefaultBranch, 'acme/app', ['job' => 'Tests'], 'job-1');

    expect(AutomationEvent::query()->pluck('automation_id')->all())->toBe([$tests->id]);
});

it('keeps a redelivered event once', function () {
    $automation = listening(attributes: ['repository_mode' => RepositoryMode::All]);

    $this->events->record(AutomationEventKind::PullRequestMerged, 'acme/app', merged(), 'pr-7');
    $this->events->record(AutomationEventKind::PullRequestMerged, 'acme/app', merged(), 'pr-7');
    $this->events->record(AutomationEventKind::PullRequestMerged, 'acme/app', merged(['number' => 8]), 'pr-8');

    expect($automation->events()->count())->toBe(2);
});

it('never wakes the automation whose work caused the event', function () {
    $automation = listening(attributes: ['repository_mode' => RepositoryMode::All]);
    $other = listening(attributes: ['repository_mode' => RepositoryMode::All]);

    $this->events->record(AutomationEventKind::PullRequestMerged, 'acme/app', merged(), 'pr-7', originAutomationId: $automation->id);

    expect($automation->events()->count())->toBe(0)
        ->and($other->events()->count())->toBe(1)
        ->and($other->events()->first()->origin_automation_id)->toBe($automation->id);
});

it('refuses a chain deeper than three, counts it as dropped and tells the owner once a day', function () {
    $automation = listening(attributes: ['repository_mode' => RepositoryMode::All]);

    expect($this->events->record(AutomationEventKind::PullRequestMerged, 'acme/app', merged(), 'pr-7', originAutomationId: 999, triggerDepth: 2))->toBe(1)
        ->and($this->events->record(AutomationEventKind::PullRequestMerged, 'acme/app', merged(), 'pr-8', originAutomationId: 999, triggerDepth: 3))->toBe(0)
        ->and($this->events->record(AutomationEventKind::PullRequestMerged, 'acme/app', merged(), 'pr-9', originAutomationId: 999, triggerDepth: 3))->toBe(0);

    expect($automation->events()->count())->toBe(1)
        ->and($automation->refresh()->events_dropped)->toBe(2);
    Queue::assertPushed(TellAutomationCreatorJob::class, 1);
    Queue::assertPushed(TellAutomationCreatorJob::class, fn (TellAutomationCreatorJob $job): bool => $job->automationId === $automation->id);
});

it('cuts long text so an issue body cannot fill a prompt', function () {
    $automation = listening(['kinds' => ['issue.opened']], ['repository_mode' => RepositoryMode::All]);

    $this->events->record(AutomationEventKind::IssueOpened, 'acme/app', ['body' => str_repeat('x', 5000), 'labels' => array_fill(0, 300, 'a')], 'issue-1');

    $payload = $automation->events()->sole()->payload;
    expect(strlen($payload['body']))->toBeLessThan(1100)->and($payload['labels'])->toHaveCount(100);
});

it('asks a job for the files of a pull request when a filter names paths, and keeps the event only when they match', function () {
    $billing = listening(['filters' => ['paths' => ['app/Billing/*']]], ['repository_mode' => RepositoryMode::All]);
    $docs = listening(['filters' => ['paths' => ['docs/*']]], ['repository_mode' => RepositoryMode::All]);
    config()->set('yak.channels.github.installation_id', 5);

    $payload = ['number' => 7, 'author' => 'ada', 'labels' => []];
    $this->events->record(AutomationEventKind::PullRequestMerged, 'acme/app', $payload, 'pr-7');

    expect(AutomationEvent::query()->count())->toBe(0);
    Queue::assertPushed(ResolveEventPathsJob::class, 2);

    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('listPullRequestFilesOrFail')->with(5, 'acme/app', 7)->once()->andReturn([['filename' => 'app/Billing/Invoice.php']]);

    foreach ([$billing, $docs] as $automation) {
        (new ResolveEventPathsJob($automation->id, 'pull_request.merged', 'acme/app', $payload, 'pr-7', null, 0))->handle($github, $this->events);
    }

    expect(AutomationEvent::query()->pluck('automation_id')->all())->toBe([$billing->id])
        ->and(AutomationEvent::query()->sole()->payload['paths'])->toBe(['app/Billing/Invoice.php']);
});

it('keeps no event for a list of no repositories', function () {
    $empty = listening(attributes: ['repository_mode' => RepositoryMode::List, 'repositories' => [], 'repository' => null]);

    expect($this->events->matches($empty, AutomationEventKind::PullRequestMerged, 'acme/app', merged()))->toBeFalse();
});

it('keeps an event of a one-repository card only for its own repository when its list is empty', function () {
    $one = listening(attributes: ['repository_mode' => RepositoryMode::One, 'repositories' => [], 'repository' => 'acme/app']);

    expect($this->events->matches($one, AutomationEventKind::PullRequestMerged, 'acme/app', merged()))->toBeTrue()
        ->and($this->events->matches($one, AutomationEventKind::PullRequestMerged, 'acme/other', merged()))->toBeFalse();
});

it('reads each dropped event in one daily digest only', function () {
    $automation = listening();
    $this->travelTo(now()->setDate(2027, 3, 1)->setTime(10, 0));
    AutomationEvents::countDropped($automation->id, 2);

    $this->travelTo(now()->setDate(2027, 3, 2)->setTime(8, 0));
    expect(AutomationEvents::droppedSince($automation->id, now()->subDay()))->toBe(2);

    $this->travelTo(now()->setDate(2027, 3, 3)->setTime(8, 0));
    expect(AutomationEvents::droppedSince($automation->id, now()->subDay()))->toBe(0);
});

it('takes events of an all-repositories card only from repositories that are on in Yak', function () {
    $automation = listening(attributes: ['repository_mode' => RepositoryMode::All]);
    Repository::factory()->create(['slug' => 'acme/off', 'is_active' => false]);

    expect($this->events->matches($automation, AutomationEventKind::PullRequestMerged, 'acme/app', merged()))->toBeTrue()
        ->and($this->events->matches($automation, AutomationEventKind::PullRequestMerged, 'acme/off', merged()))->toBeFalse()
        ->and($this->events->matches($automation, AutomationEventKind::PullRequestMerged, 'acme/unknown', merged()))->toBeFalse()
        ->and($this->events->matches($automation, AutomationEventKind::PullRequestMerged, null, merged()))->toBeTrue();
});

it('matches a paths filter against every path of a push, not only the first 100 it keeps', function () {
    $billing = listening(['filters' => ['paths' => ['app/Billing/*']]], ['repository_mode' => RepositoryMode::All]);
    $paths = [...array_map(fn (int $number): string => "docs/page-{$number}.md", range(1, 150)), 'app/Billing/Invoice.php'];

    expect($this->events->record(AutomationEventKind::PullRequestMerged, 'acme/app', merged(['paths' => $paths]), 'push-1'))->toBe(1)
        ->and(count($billing->events()->sole()->payload['paths']))->toBe(100);
});
