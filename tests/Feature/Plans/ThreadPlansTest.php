<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\StartChildThreadJob;
use App\Jobs\Threads\GenerateThreadTitleJob;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Plans\ThreadPlans;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\Repos\RepositoryAccess;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/PlanHelpers.php';

it('a clear plan starts all parts at once', function () {
    $parent = planParent();

    $result = proposePlan($parent, [planPart('api'), planPart('site', ['repo' => 'acme/website', 'merge_after' => ['api'], 'why' => 'The site needs the API first.'])]);

    $plan = ThreadPlan::query()->where('thread_id', $parent->id)->sole();
    $children = Thread::query()->where('parent_thread_id', $parent->id)->orderBy('id')->get();

    expect($result->isError)->toBeFalse()
        ->and($plan->started_at)->not->toBeNull()
        ->and($children)->toHaveCount(2)
        ->and($plan->parts()->pluck('child_thread_id')->all())->toBe($children->pluck('id')->all())
        ->and($children[1]->repo)->toBe('acme/website');
    Queue::assertPushed(StartChildThreadJob::class, 2);
});

it('wait_for_approval starts nothing until Start', function () {
    $parent = planParent();

    $result = proposePlan($parent, [planPart('api'), planPart('site')], ['wait_for_approval' => true]);
    $plan = ThreadPlan::query()->where('thread_id', $parent->id)->sole();

    expect($result->content)->toContain('Nothing starts until a person presses Start')
        ->and($plan->started_at)->toBeNull()
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(0);
    Queue::assertNotPushed(StartChildThreadJob::class);
    Queue::assertPushed(GenerateThreadTitleJob::class, fn (GenerateThreadTitleJob $job): bool => $job->reason === 'plan');

    $starter = User::factory()->create();
    app(ThreadPlans::class)->start($plan, $starter);

    expect($plan->refresh()->started_by_user_id)->toBe($starter->id)
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(2);
});

it('a plan for side work leaves the name of the thread alone', function () {
    $withPullRequest = planParent();
    ThreadRepository::factory()->create(['thread_id' => $withPullRequest->id, 'repo' => 'side-work', 'pull_request_number' => 7]);
    proposePlan($withPullRequest, [planPart('api')]);

    Queue::assertNotPushed(GenerateThreadTitleJob::class);

    $planned = planParent();
    proposePlan($planned, [planPart('api')]);
    proposePlan($planned, [planPart('api'), planPart('site')]);

    Queue::assertPushed(GenerateThreadTitleJob::class, 1);
});

it('an unknown repository, a double key, a circle or more than 12 parts is refused with one sentence and starts nothing', function (array $parts, string $sentence) {
    $parent = planParent();

    $result = proposePlan($parent, $parts);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain($sentence)
        ->and(ThreadPlan::query()->count())->toBe(0)
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'unknown repository' => [fn () => [planPart('api', ['repo' => 'acme/missing'])], 'not one of the active repositories. Use one of: acme/app, acme/website'],
    'double key' => [fn () => [planPart('api'), planPart('api')], 'used twice'],
    'circle' => [fn () => [planPart('a', ['merge_after' => ['b']]), planPart('b', ['merge_after' => ['a']])], 'wait for each other in a circle'],
    'unknown merge_after' => [fn () => [planPart('a', ['merge_after' => ['zzz']])], 'not a key of this plan'],
    'thirteen parts' => [fn () => array_map(fn (int $number): array => planPart("part{$number}"), range(1, 13)), 'between 1 and 12'],
    'no parts' => [fn () => [], 'between 1 and 12'],
]);

it('the same call twice starts nothing twice', function () {
    $parent = planParent();
    $parts = [planPart('api'), planPart('site')];

    proposePlan($parent, $parts);
    proposePlan($parent, $parts);

    expect(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(2)
        ->and(ThreadPlan::query()->count())->toBe(1);
    Queue::assertPushed(StartChildThreadJob::class, 2);
});

it('a second plan adds parts and changes parts that have not started', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api')], ['wait_for_approval' => true]);

    proposePlan($parent, [planPart('api', ['brief' => 'A better brief.']), planPart('site')], ['wait_for_approval' => true]);
    $plan = ThreadPlan::query()->sole();

    expect($plan->parts()->count())->toBe(2)
        ->and($plan->parts()->where('key', 'api')->value('brief'))->toBe('A better brief.')
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(0);

    app(ThreadPlans::class)->start($plan, null);
    proposePlan($parent, [planPart('api', ['brief' => 'Too late.']), planPart('docs', ['repo' => 'acme/website'])]);

    $api = Thread::query()->where('parent_thread_id', $parent->id)->where('name', 'api')->sole();

    expect($plan->parts()->count())->toBe(3)
        ->and($plan->parts()->where('key', 'api')->value('brief'))->toBe('A better brief.')
        ->and($api->brief)->toBe('A better brief.')
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(3);
});

it('a corrected plan that waits replaces the old one and keeps waiting', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('database'), planPart('docs')], ['wait_for_approval' => true, 'needs_joint_test' => true]);

    $result = proposePlan($parent, [planPart('backend'), planPart('docs')]);
    $plan = ThreadPlan::query()->sole();

    expect($result->content)->toContain('Plan saved with 2 parts (Backend, Docs)')->toContain('Left out: Api, Database.')
        ->and($plan->isStarted())->toBeFalse()
        ->and($plan->needs_joint_test)->toBeTrue();

    app(ThreadPlans::class)->start($plan, null);

    expect(Thread::query()->where('parent_thread_id', $parent->id)->orderBy('id')->pluck('name')->all())->toBe(['backend', 'docs']);
});

it('the answer says which parts started, which already run and how to change those', function () {
    $parent = planParent();

    expect(proposePlan($parent, [planPart('api')])->content)->toContain('Started 1 sub-thread')->toContain('(Api).')->not->toContain('already');

    $result = proposePlan($parent, [planPart('api', ['brief' => 'Too late.']), planPart('docs')]);

    expect($result->isError)->toBeFalse()
        ->and($result->content)
        ->toContain('Started 1 sub-thread')->toContain('(Docs).')
        ->toContain('Not changed, because it has started already: Api.')
        ->toContain('send_message');

    expect(proposePlan($parent, [planPart('api', ['brief' => 'Too late.'])])->content)
        ->toContain('Nothing new started.')
        ->toContain('Not changed, because it has started already: Api.');
});

it('a new part can wait for a part that already runs', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api')]);

    $result = proposePlan($parent, [planPart('docs', ['merge_after' => ['api'], 'why' => 'The docs show the API.'])]);
    $parts = ThreadPlan::query()->sole()->parts()->orderBy('position')->get();

    expect($result->isError)->toBeFalse()
        ->and($parts->pluck('key')->all())->toBe(['api', 'docs'])
        ->and($parts[1]->merge_after)->toBe(['api'])
        ->and(Thread::query()->findOrFail($parts[0]->child_thread_id)->primaryRepository->merge_position)->toBe(1)
        ->and(Thread::query()->findOrFail($parts[1]->child_thread_id)->primaryRepository->merge_position)->toBe(2);
});

it('a circle through a part that already runs is refused and stores nothing', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api', ['merge_after' => ['docs']]), planPart('docs')]);

    $result = proposePlan($parent, [planPart('site', ['merge_after' => ['api']]), planPart('docs', ['merge_after' => ['site']])]);

    expect($result->isError)->toBeFalse();

    $waiting = planParent();
    proposePlan($waiting, [planPart('api', ['merge_after' => ['docs']]), planPart('docs')], ['wait_for_approval' => true]);
    $plan = ThreadPlan::query()->where('thread_id', $waiting->id)->sole();
    $plan->parts()->where('key', 'api')->update(['child_thread_id' => Thread::factory()->create()->id]);

    $result = proposePlan($waiting, [planPart('docs', ['merge_after' => ['api']])]);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('circle')
        ->and($plan->parts()->where('key', 'docs')->value('merge_after'))->toBe([]);
});

it('parts that a correction leaves out do not count for the limit', function () {
    $parent = planParent();
    config(['yak.threads.max_children' => 3]);
    proposePlan($parent, [planPart('a'), planPart('b'), planPart('c')], ['wait_for_approval' => true]);

    expect(proposePlan($parent, [planPart('d'), planPart('e')])->isError)->toBeFalse()
        ->and(proposePlan($parent, [planPart('d'), planPart('e'), planPart('f'), planPart('g')])->content)->toContain('at most 3 parts');
});

it('a part that cannot start shows why and can be tried again', function () {
    $parent = planParent();
    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult(false, 'Install the Yak GitHub app on acme/website, or ask an admin.');
        }
    });

    $result = proposePlan($parent, [planPart('api'), planPart('site', ['repo' => 'acme/website'])]);
    $plan = ThreadPlan::query()->sole();
    $site = $plan->parts()->where('key', 'site')->sole();

    expect($result->content)->toContain('could not start')
        ->and($plan->parts()->where('key', 'api')->sole()->child_thread_id)->not->toBeNull()
        ->and($site->child_thread_id)->toBeNull()
        ->and($site->start_error)->toContain('Install the Yak GitHub app');

    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult(true);
        }
    });
    app(ThreadPlans::class)->retryPart($plan, 'site', null);

    expect($site->refresh()->child_thread_id)->not->toBeNull()->and($site->start_error)->toBeNull();
});

it('two people press Start: one start', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('site')], ['wait_for_approval' => true]);
    $plan = ThreadPlan::query()->sole();
    [$first, $second] = [User::factory()->create(), User::factory()->create()];

    $firstWon = app(ThreadPlans::class)->start($plan, $first);
    $secondWon = app(ThreadPlans::class)->start(ThreadPlan::query()->sole(), $second);

    expect($firstWon)->toBeTrue()->and($secondWon)->toBeFalse()
        ->and($plan->refresh()->started_by_user_id)->toBe($first->id)
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(2);
    Queue::assertPushed(StartChildThreadJob::class, 2);
});

it('the plan writes merge_position and merge_reason at spawn', function () {
    $parent = planParent();

    proposePlan($parent, [
        planPart('site', ['repo' => 'acme/website', 'merge_after' => ['api'], 'why' => 'The site needs the API first.']),
        planPart('api'),
    ]);

    $api = Thread::query()->where('name', 'api')->sole()->primaryRepository;
    $site = Thread::query()->where('name', 'site')->sole()->primaryRepository;

    expect($api->merge_position)->toBe(1)->and($api->merge_reason)->toBeNull()
        ->and($site->merge_position)->toBe(2)->and($site->merge_reason)->toBe('The site needs the API first.');
});

it('a part opens a pull request, takes the title of the part and Yak chooses the model a person can change before the start', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('site', ['model' => 'opus'])], ['wait_for_approval' => true]);
    $plan = ThreadPlan::query()->sole();

    expect($plan->parts()->where('key', 'api')->value('model'))->toBe(config('yak.sandbox.default_child_model'));

    app(ThreadPlans::class)->updatePart($plan, 'api', ['model' => 'haiku', 'effort' => 'low', 'brief' => 'Changed brief.'], null);
    app(ThreadPlans::class)->start($plan->refresh(), null);

    $api = Thread::query()->where('name', 'api')->sole();

    expect($api->opens_pull_request)->toBeTrue()
        ->and($api->title)->toBe('Build the api part')
        ->and($api->model)->toBe('haiku')
        ->and($api->effort)->toBe('low')
        ->and($api->brief)->toBe('Changed brief.')
        ->and(fn () => app(ThreadPlans::class)->updatePart($plan, 'api', ['model' => 'opus'], null))->toThrow(ThreadActionRefused::class);
});

it('a part that is left out never starts', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('site')], ['wait_for_approval' => true]);
    $plan = ThreadPlan::query()->sole();

    app(ThreadPlans::class)->leaveOut($plan, 'site', null);
    app(ThreadPlans::class)->start($plan->refresh(), null);

    expect(Thread::query()->where('parent_thread_id', $parent->id)->pluck('name')->all())->toBe(['api']);
});

it('a sub-thread cannot propose a plan', function () {
    $parent = planParent();
    $child = Thread::factory()->child($parent)->create();

    $result = proposePlan($child, [planPart('api')]);

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('cannot spawn');
});
