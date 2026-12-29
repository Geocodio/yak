<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\StartChildThreadJob;
use App\Jobs\Threads\GenerateThreadTitleJob;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Plans\ThreadPlans;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/PlanFamilyHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

it('starts every part of a clear plan at once, in merge order', function () {
    $parent = planParent();
    config(['yak.sandbox.default_child_model' => 'sonnet']);

    $result = proposePlan($parent, [
        planPart('site', ['repo' => 'acme/website', 'merge_after' => ['api'], 'why' => 'The site needs the API first.']),
        planPart('api'),
    ], ['headline' => str_repeat('h', 200)]);
    ['api' => $api, 'site' => $site] = partThreads($parent);
    $plan = ThreadPlan::query()->sole();

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toBe('Started 2 sub-threads (Api, Site). Results come back to this thread on their own. End your turn and write no code here.')
        ->and($plan->headline)->toBe(str_repeat('h', 160))
        ->and($plan->started_at)->not->toBeNull()
        ->and($plan->started_by_user_id)->toBeNull()
        ->and($plan->needs_joint_test)->toBeFalse()
        ->and($plan->parts()->pluck('child_thread_id')->all())->toBe([$api->id, $site->id])
        ->and($site->repo)->toBe('acme/website')
        ->and($api->only(['title', 'brief', 'model', 'opens_pull_request']))->toBe(['title' => 'Build the api part', 'brief' => 'Do the api work.', 'model' => 'sonnet', 'opens_pull_request' => true])
        ->and($api->headTask()->description)->toBe('Do the api work.')
        ->and($api->primaryRepository->only(['merge_position', 'merge_reason']))->toBe(['merge_position' => 1, 'merge_reason' => null])
        ->and($site->primaryRepository->only(['merge_position', 'merge_reason']))->toBe(['merge_position' => 2, 'merge_reason' => 'The site needs the API first.']);
    Queue::assertPushed(StartChildThreadJob::class, 2);
});

it('starts nothing until Start when the plan waits, and then starts it once', function () {
    $parent = planParent();

    $result = proposePlan($parent, [planPart('api'), planPart('site', ['model' => 'opus'])], ['wait_for_approval' => true]);
    $plan = ThreadPlan::query()->sole();

    expect($result->content)->toBe('Plan saved with 2 parts (Api, Site). Nothing starts until a person presses Start. Say that the plan waits for them and end your turn.')
        ->and($plan->isStarted())->toBeFalse()
        ->and(partThreads($parent))->toBe([])
        ->and($plan->parts()->where('key', 'api')->value('model'))->toBe(config('yak.sandbox.default_child_model'));
    Queue::assertNotPushed(StartChildThreadJob::class);
    Queue::assertPushed(GenerateThreadTitleJob::class, fn (GenerateThreadTitleJob $job): bool => $job->reason === 'plan');

    $plans = app(ThreadPlans::class);
    $plans->updatePart($plan, 'api', ['model' => 'haiku', 'effort' => 'low', 'brief' => ' Changed brief. '], null);
    // Empty values change nothing.
    $plans->updatePart($plan, 'api', ['model' => '', 'effort' => '', 'brief' => '  '], null);

    expect(fn () => $plans->updatePart($plan, 'api', ['effort' => 'enormous'], null))->toThrow(ThreadActionRefused::class, 'Choose one of the listed effort levels.');

    [$first, $second] = User::factory(2)->create()->all();

    expect($plans->start($plan, $first))->toBeTrue()
        ->and($plans->start(ThreadPlan::query()->sole(), $second))->toBeFalse()
        ->and($plan->refresh()->started_by_user_id)->toBe($first->id)
        ->and(partThreads($parent)['api']->only(['model', 'effort', 'brief']))->toBe(['model' => 'haiku', 'effort' => 'low', 'brief' => 'Changed brief.'])
        ->and(partThreads($parent))->toHaveCount(2)
        ->and(fn () => $plans->updatePart($plan, 'api', ['model' => 'opus'], null))->toThrow(ThreadActionRefused::class, 'This part has started already.');
    Queue::assertPushed(StartChildThreadJob::class, 2);
});

it('refuses a plan it cannot run with one sentence and stores, starts and queues nothing', function () {
    $parent = planParent();
    $thirteen = array_map(fn (int $number): array => planPart("part{$number}"), range(1, 13));
    $cases = [
        'not one of the active repositories. Use one of: acme/app, acme/website.' => [planPart('api', ['repo' => 'acme/missing'])],
        'The key "api" is used twice.' => [planPart('api'), planPart('api')],
        'wait for each other in a circle' => [planPart('a', ['merge_after' => ['b']]), planPart('b', ['merge_after' => ['a']])],
        'merge_after of "a" names zzz, which is not a key of this plan.' => [planPart('a', ['merge_after' => ['zzz']])],
        'between 1 and 12' => $thirteen,
        'A plan needs between 1 and 12 parts.' => [],
        'Every part needs a key, a name, a title, a repo and a brief.' => [planPart('api', ['brief' => '  '])],
        'Unknown model.' => [planPart('api', ['model' => 'nonsense'])],
    ];

    foreach ($cases as $sentence => $parts) {
        $result = proposePlan($parent, $parts);

        expect($result->isError)->toBeTrue()->and($result->content)->toContain($sentence);
    }

    expect(ThreadPlan::query()->count())->toBe(0)->and(partThreads($parent))->toBe([]);
    Queue::assertNothingPushed();

    $child = Thread::factory()->child($parent)->create();

    expect(proposePlan($child, [planPart('api')])->content)->toContain('cannot spawn');
});

it('limits a plan to the smaller of 12 and the configured number of sub-threads, without the parts left out', function () {
    $parent = planParent();
    config(['yak.threads.max_children' => 3]);
    $parts = fn (string ...$keys): array => array_map(planPart(...), $keys);

    expect(proposePlan($parent, $parts('a', 'b', 'c'), ['wait_for_approval' => true])->isError)->toBeFalse()
        ->and(proposePlan($parent, $parts('d', 'e'))->isError)->toBeFalse()
        ->and(proposePlan($parent, $parts('d', 'e', 'f', 'g'))->content)->toBe('A plan has at most 3 parts.');
});

it('takes no name from a plan for side work of a thread with its own pull request, and names a growing plan once', function () {
    $withPullRequest = planParent();
    ThreadRepository::factory()->withPullRequest(7)->create(['thread_id' => $withPullRequest->id, 'repo' => 'side-work']);
    proposePlan($withPullRequest, [planPart('api')]);
    Queue::assertNotPushed(GenerateThreadTitleJob::class);

    $planned = planParent();
    proposePlan($planned, [planPart('api')]);
    proposePlan($planned, [planPart('api'), planPart('site')]);
    Queue::assertPushed(GenerateThreadTitleJob::class, 1);
});

it('starts nothing twice when the same plan arrives again, also from a restarted runner', function () {
    [$thread] = runningTurnFor();
    $parent = planParent();
    $thread->forceFill(['repo' => 'acme/app', 'branch' => 'yak/plan'])->save();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $line = ['type' => 'yak.tool_call', 'call_id' => '11111111-1111-4111-8111-111111111111', 'tool' => 'propose_plan', 'input' => ['headline' => 'Add the export', 'parts' => [planPart('api'), planPart('site')]]];

    pushRunnerLine($thread, 1, $line);
    pushRunnerLine($thread, 2, $line);
    pushRunnerLine($thread, 3, [...$line, 'call_id' => '22222222-2222-4222-8222-222222222222']);

    expect(partThreads($thread))->toHaveCount(2)
        ->and(ThreadPlan::query()->where('thread_id', $thread->id)->count())->toBe(1);
    Queue::assertPushed(StartChildThreadJob::class, 2);
});

it('replaces the parts that have not started with a corrected plan, which keeps waiting', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('database'), planPart('docs')], ['wait_for_approval' => true, 'needs_joint_test' => true]);

    $result = proposePlan($parent, [planPart('backend'), planPart('docs', ['brief' => 'A better brief.'])]);
    $plan = ThreadPlan::query()->sole();

    expect($result->content)->toContain('Plan saved with 2 parts (Backend, Docs). Left out: Api, Database.')
        ->and($plan->isStarted())->toBeFalse()
        ->and($plan->needs_joint_test)->toBeTrue()
        ->and($plan->parts()->where('key', 'docs')->value('brief'))->toBe('A better brief.')
        ->and($plan->parts()->where('key', 'api')->value('position'))->toBe(0)
        // A part that was left out already is not reported again.
        ->and(proposePlan($parent, [planPart('backend'), planPart('docs')])->content)->not->toContain('Left out');

    app(ThreadPlans::class)->start($plan, null);

    expect(array_keys(partThreads($parent)))->toBe(['backend', 'docs']);
});

it('leaves a started part as it is, adds new parts after it and says what happened', function () {
    $parent = planParent();

    expect(proposePlan($parent, [planPart('api')])->content)->toStartWith('Started 1 sub-thread')->toContain('(Api). Results come back')->not->toContain('already');

    $result = proposePlan($parent, [planPart('api', ['brief' => 'Too late.']), planPart('docs', ['merge_after' => ['api'], 'why' => 'The docs show the API.'])]);
    $parts = ThreadPlan::query()->sole()->parts()->get();

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toContain('Started 1 sub-thread')->toContain('(Docs).')
        ->toContain('Not changed, because it has started already: Api. To change such a part, write to its sub-thread with send_message.')
        ->and($parts->pluck('key')->all())->toBe(['api', 'docs'])
        ->and($parts[0]->brief)->toBe('Do the api work.')
        ->and($parts[1]->merge_after)->toBe(['api'])
        ->and(partThreads($parent)['api']->brief)->toBe('Do the api work.')
        ->and(partThreads($parent)['docs']->primaryRepository->merge_position)->toBe(2)
        ->and(proposePlan($parent, [planPart('api', ['brief' => 'Too late.'])])->content)->toStartWith('Nothing new started.')->toContain('Not changed, because it has started already: Api.')
        // A new order for a part that runs is ignored, so it makes no circle.
        ->and(proposePlan($parent, [planPart('site', ['merge_after' => ['api']]), planPart('docs', ['merge_after' => ['site']])])->isError)->toBeFalse();
});

it('refuses a circle through a part that runs already and stores nothing', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api', ['merge_after' => ['docs']]), planPart('docs')], ['wait_for_approval' => true]);
    $plan = ThreadPlan::query()->sole();
    $plan->parts()->where('key', 'api')->update(['child_thread_id' => Thread::factory()->create()->id]);

    $result = proposePlan($parent, [planPart('docs', ['merge_after' => ['api']])]);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('circle')
        ->and($plan->parts()->where('key', 'docs')->value('merge_after'))->toBe([]);
});

it('never starts a part that was left out', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('site')], ['wait_for_approval' => true]);
    $plan = ThreadPlan::query()->sole();

    app(ThreadPlans::class)->leaveOut($plan, 'api', null);
    app(ThreadPlans::class)->start($plan->refresh(), null);

    expect(array_keys(partThreads($parent)))->toBe(['site'])
        ->and($plan->parts()->where('key', 'site')->value('position'))->toBe(1);
});

it('keeps the reason on a part that cannot start, starts the others and can try again', function () {
    $parent = planParent();
    $access = new class extends RepositoryAccess
    {
        public bool $allows = false;

        public function __construct() {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return $this->allows || $slug !== 'acme/website' ? new RepositoryAccessResult(true) : new RepositoryAccessResult(false, 'Install the Yak GitHub app on acme/website, or ask an admin.');
        }

        public function refusalForThread(Thread $thread, string $slug): ?string
        {
            return null;
        }
    };
    app()->instance(RepositoryAccess::class, $access);

    $result = proposePlan($parent, [planPart('api', ['merge_after' => ['site']]), planPart('site', ['repo' => 'acme/website'])]);
    $plan = ThreadPlan::query()->sole();
    $site = $plan->parts()->where('key', 'site')->sole();

    expect($result->content)->toContain('These parts could not start: Site (Install the Yak GitHub app')
        ->toContain('The person can try again from the board.')
        ->and($plan->parts()->where('key', 'api')->sole()->child_thread_id)->not->toBeNull()
        ->and($site->child_thread_id)->toBeNull()
        ->and($site->start_error)->toContain('Install the Yak GitHub app');

    $access->allows = true;
    [$priya, $sam] = [User::factory()->create(['name' => 'Priya Shah']), User::factory()->create(['name' => 'Sam Lee'])];
    app(ThreadParticipants::class)->record($parent, $priya);
    app(ThreadParticipants::class)->record($parent, $sam);
    app(ThreadPlans::class)->retryPart($plan, 'site', $sam);

    expect($site->refresh()->child_thread_id)->not->toBeNull()
        ->and($site->start_error)->toBeNull()
        ->and(threadActions($parent))->toBe(['Sam Lee plan.part_retried']);
});
