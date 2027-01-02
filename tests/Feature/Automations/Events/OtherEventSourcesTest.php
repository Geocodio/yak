<?php

use App\Enums\RepositoryMode;
use App\Enums\ThreadVisibility;
use App\Events\TurnFailed;
use App\Jobs\Deployments\ReportPreviewFailureJob;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Automations\Events\ThreadEventSource;
use App\Services\PreviewRepair\PreviewFailureReporter;
use App\Services\Threads\ThreadCloser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        Queue::fake();
        $this->repository = Repository::factory()->create(['slug' => 'acme/web', 'sentry_projects' => ['backend']]);
    };
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        foreach ([AutomationNotice::class, PreviewFailureReporter::class] as $class) {
            app()->forgetInstance($class);
        }
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

/** @param  list<string>  $kinds */
function eventsAreaOtherListener(array $kinds, array $attributes = []): Automation
{
    return Automation::factory()->active()->event()->create(['event_trigger' => ['kinds' => $kinds, 'batch' => 'each'], 'repository_mode' => RepositoryMode::All, ...$attributes]);
}

function eventsAreaPostSentry(array $payload): bool
{
    $body = (string) json_encode($payload);

    return (bool) test()->call('POST', '/webhooks/sentry', content: $body, server: ['HTTP_Sentry-Hook-Signature' => hash_hmac('sha256', $body, 'sentry-secret'), 'CONTENT_TYPE' => 'application/json'])->assertSuccessful()->json('recorded');
}

function eventsAreaPostLinear(array $payload, string $secret): mixed
{
    $body = (string) json_encode(['organizationId' => TEST_WORKSPACE_ID, 'type' => 'Issue', ...$payload]);

    return test()->call('POST', '/webhooks/linear', content: $body, server: ['HTTP_Linear-Signature' => signLinearPayload($body, $secret), 'HTTP_Linear-Event' => 'Issue', 'CONTENT_TYPE' => 'application/json'])->assertOk()->json('recorded');
}

it('records what Sentry and Linear send, in the repository they belong to', function (): void {
    (function (): void {
        config()->set('yak.channels.sentry', ['driver' => 'sentry', 'auth_token' => 't', 'webhook_secret' => 'sentry-secret', 'org_slug' => 'acme', 'region_url' => 'https://us.sentry.io']);
        (new ChannelServiceProvider(app()))->boot();
        $automation = eventsAreaOtherListener(['sentry.alert', 'sentry.resolved', 'sentry.regressed']);
        $issue = ['id' => '12', 'title' => 'Boom', 'permalink' => 'https://sentry.io/i/12', 'project' => ['slug' => 'backend']];

        eventsAreaPostSentry(['action' => 'triggered', 'data' => ['event' => ['event_id' => 'e1', 'issue_id' => '12', 'title' => 'Boom', 'level' => 'error', 'web_url' => 'https://sentry.io/i/12', 'url' => 'https://sentry.io/api/0/projects/acme/backend/events/e1/']]]);
        $resolved = eventsAreaPostSentry(['action' => 'resolved', 'data' => ['issue' => $issue], 'actor' => ['name' => 'ada']]);
        $regressed = eventsAreaPostSentry(['action' => 'unresolved', 'data' => ['issue' => [...$issue, 'substatus' => 'regressed']]]);
        $ongoing = eventsAreaPostSentry(['action' => 'unresolved', 'data' => ['issue' => [...$issue, 'id' => '13', 'substatus' => 'ongoing']]]);
        $assigned = eventsAreaPostSentry(['action' => 'assigned', 'data' => ['issue' => [...$issue, 'id' => '14']]]);

        $events = $automation->events()->orderBy('id')->get();
        expect([$resolved, $regressed, $ongoing, $assigned])->toBe([true, true, false, false])
            ->and($events->map(fn ($event): string => $event->kind->value)->all())->toBe(['sentry.alert', 'sentry.resolved', 'sentry.regressed'])
            ->and($events->pluck('repository')->unique()->all())->toBe(['acme/web'])
            ->and($events[0]->payload)->toBe(['issue_id' => '12', 'title' => 'Boom', 'url' => 'https://sentry.io/i/12', 'level' => 'error', 'project' => 'backend'])
            ->and($events[1]->payload)->toBe(['issue_id' => '12', 'title' => 'Boom', 'url' => 'https://sentry.io/i/12', 'project' => 'backend', 'author' => 'ada']);

        $this->repository->update(['is_active' => false]);
        eventsAreaPostSentry(['action' => 'resolved', 'data' => ['issue' => [...$issue, 'id' => '15']]]);

        expect($automation->events()->orderByDesc('id')->first()->repository)->toBeNull();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $secret = enableLinearChannel();
        linearConnection();
        $automation = eventsAreaOtherListener(['linear.issue_created', 'linear.issue_state_changed']);
        $data = ['id' => 'abc', 'identifier' => 'ENG-1', 'title' => 'Slow page', 'state' => ['name' => 'In Progress'], 'team' => ['key' => 'ENG'], 'labels' => [['name' => 'perf']]];

        $created = eventsAreaPostLinear(['action' => 'create', 'data' => $data, 'actor' => ['name' => 'Ada'], 'url' => 'https://linear.app/x/ENG-1'], $secret);
        eventsAreaPostLinear(['action' => 'update', 'data' => $data, 'updatedFrom' => ['stateId' => 'old'], 'createdAt' => 't1'], $secret);
        $renamed = eventsAreaPostLinear(['action' => 'update', 'data' => $data, 'updatedFrom' => ['title' => 'old title']], $secret);
        eventsAreaPostLinear(['action' => 'remove', 'data' => $data], $secret);
        eventsAreaPostLinear(['organizationId' => 'stranger', 'action' => 'create', 'data' => ['id' => 'other']], $secret);

        $events = $automation->events()->orderBy('id')->get();
        expect([$created, $renamed])->toBe([true, false])
            ->and($events->map(fn ($event): string => $event->kind->value)->all())->toBe(['linear.issue_created', 'linear.issue_state_changed'])
            ->and($events[0]->repository)->toBeNull()
            ->and($events[0]->payload)->toBe(['identifier' => 'ENG-1', 'title' => 'Slow page', 'url' => 'https://linear.app/x/ENG-1', 'state' => 'In Progress', 'team' => 'ENG', 'labels' => ['perf'], 'author' => 'Ada']);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $secret = enableLinearChannel();
        linearConnection();
        foreach (['acme/my-cli', 'umbrella/my-cli'] as $slug) {
            Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug]);
        }
        $listed = eventsAreaOtherListener(['linear.issue_created'], ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/web']]);
        $elsewhere = eventsAreaOtherListener(['linear.issue_created'], ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/api']]);
        $all = eventsAreaOtherListener(['linear.issue_created']);

        eventsAreaPostLinear(['action' => 'create', 'data' => ['id' => 'a', 'description' => "Broken.\nrepo: acme/web"]], $secret);
        eventsAreaPostLinear(['action' => 'create', 'data' => ['id' => 'b', 'description' => 'Broken.']], $secret);
        eventsAreaPostLinear(['action' => 'create', 'data' => ['id' => 'c', 'description' => 'repo: my-cli']], $secret);

        expect($listed->events()->pluck('repository')->all())->toBe(['acme/web'])
            ->and($elsewhere->events()->count())->toBe(0)
            ->and($all->events()->orderBy('id')->pluck('repository')->all())->toBe(['acme/web', null]);
    })->call($this);
});

it('records threads, failed turns, results and failed previews with their origin', function (): void {
    (function (): void {
        $automation = eventsAreaOtherListener(['thread.opened', 'thread.closed']);
        $other = eventsAreaOtherListener(['thread.opened', 'thread.closed']);
        $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'trigger_depth' => 2]);
        $thread = Thread::factory()->create(['repo' => 'acme/web', 'title' => 'Tidy up', 'automation_run_id' => $run->id]);

        app(ThreadEventSource::class)->opened($thread);
        app(ThreadCloser::class)->close($thread, 'quiet');

        $events = $other->events()->orderBy('id')->get();
        expect($automation->events()->count())->toBe(0)
            ->and($events->map(fn ($event): string => $event->kind->value)->all())->toBe(['thread.opened', 'thread.closed'])
            ->and($events[0])->origin_automation_id->toBe($automation->id)->trigger_depth->toBe(2)->repository->toBe('acme/web')
            ->and($events[0]->payload)->toBe(['thread_id' => $thread->id, 'title' => 'Tidy up', 'source' => $thread->source->value])
            ->and($events[1]->payload)->toBe(['thread_id' => $thread->id, 'title' => 'Tidy up', 'source' => $thread->source->value, 'reason' => 'quiet']);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = eventsAreaOtherListener(['thread.failed']);
        $thread = Thread::factory()->create(['repo' => 'acme/web']);
        $turn = TaskRun::factory()->create(['thread_id' => $thread->id]);

        event(new TurnFailed($turn));
        event(new TurnFailed($turn));

        expect($automation->events()->sole()->payload['thread_id'])->toBe($thread->id);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $producer = eventsAreaOtherListener(['automation.result'], ['name' => 'Producer']);
        $listener = eventsAreaOtherListener(['automation.result']);
        $run = AutomationRun::factory()->create(['automation_id' => $producer->id, 'trigger_depth' => 1]);
        $thread = Thread::factory()->create(['repo' => 'acme/web', 'automation_run_id' => $run->id]);
        $this->mock(AutomationNotice::class)->shouldReceive('tellResult')->once();

        app(AutomationOutcomes::class)->finish($run, $thread, 'result', 'Two PRs need you');

        expect($producer->events()->count())->toBe(0)
            ->and($listener->events()->sole())->origin_automation_id->toBe($producer->id)->trigger_depth->toBe(1)->repository->toBe('acme/web')
            ->and($listener->events()->sole()->payload)->toBe(['automation' => 'Producer', 'automation_id' => $producer->id, 'run_id' => $run->id, 'headline' => 'Two PRs need you', 'thread_id' => $thread->id]);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $origin = eventsAreaOtherListener(['preview.failed']);
        $other = eventsAreaOtherListener(['preview.failed']);
        $run = AutomationRun::factory()->create(['automation_id' => $origin->id]);
        ThreadRepository::factory()->withPullRequest(9)->create(['repo' => 'acme/web', 'thread_id' => Thread::factory()->create(['started_by_run_id' => $run->id])->id]);
        $deployment = BranchDeployment::factory()->create(['repository_id' => $this->repository->id, 'pr_number' => 9]);
        $this->mock(PreviewFailureReporter::class)->shouldReceive('report')->once();

        (new ReportPreviewFailureJob($deployment->id, commitSha: 'failed-sha'))->handle(app(PreviewFailureReporter::class));

        expect($origin->events()->count())->toBe(0)
            ->and($other->events()->sole()->payload)->toBe(['branch' => $deployment->branch_name, 'number' => 9, 'sha' => 'failed-sha'])
            ->and($other->events()->sole()->origin_automation_id)->toBe($origin->id);
    })->call($this);
});

it('gives the events of private threads and automations only to the private automations of their person', function (): void {
    (function (): void {
        $owner = User::factory()->create();
        $mine = eventsAreaOtherListener(['thread.opened', 'automation.result'], ['is_private' => true, 'created_by_user_id' => $owner->id]);
        $theirs = eventsAreaOtherListener(['thread.opened', 'automation.result'], ['is_private' => true, 'created_by_user_id' => User::factory()->create()->id]);
        $team = eventsAreaOtherListener(['thread.opened', 'automation.result']);
        $private = Thread::factory()->private($owner)->create(['repo' => 'acme/web']);
        $source = app(ThreadEventSource::class);
        $resultOf = fn (bool $isPrivate): AutomationRun => AutomationRun::factory()->create(['automation_id' => Automation::factory()->create(['is_private' => $isPrivate, 'created_by_user_id' => $owner->id])->id, 'trigger_depth' => 0]);
        $taken = fn (): array => [$mine->events()->count(), $theirs->events()->count(), $team->events()->count()];

        $source->opened($private);
        expect($taken())->toBe([1, 0, 0]);

        $source->result($resultOf(true), null, 'Done');
        expect($taken())->toBe([2, 0, 0]);

        $source->result($resultOf(false), $private, 'The customer list leaked');
        expect($taken())->toBe([3, 0, 0]);

        $source->opened(Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'repo' => 'acme/web']));
        expect($taken())->toBe([4, 1, 1]);
    })->call($this);
});
