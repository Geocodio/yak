<?php

use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Repositories\ArmApprovalsJob;
use App\Models\ActionRun;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\User;
use App\Services\ReviewApprovalPolicy;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->admin()->create();
    $this->actingAs($this->user);
    $this->repository = Repository::factory()->create();
});

/** GitHub as arming and the page see it: a branch with or without required checks, or an answer with an error status. */
function repositorySettingsBranch(bool|int $protection): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + (is_int($protection) ? ['api.github.com/*' => Http::response(['message' => 'Resource not accessible by integration'], $protection)] : [
        'api.github.com/repos/*/rules/branches/*' => Http::response([]),
        'api.github.com/repos/*/branches/*' => Http::response(['protection' => $protection ? ['enabled' => true, 'required_status_checks' => ['enforcement_level' => 'everyone', 'checks' => [['context' => 'ci']], 'contexts' => ['ci']]] : ['enabled' => false]]),
        'api.github.com/repos/*/pulls*' => Http::response([]),
    ]));
}

/** Asks to arm the level, lets the queued check run and returns its run. */
function repositorySettingsArm(Repository $repository, int $level = 2): ActionRun
{
    test()->put(route('repos.approvals.update', $repository), ['level' => $level, 'mode' => 'enforce'])->assertSessionHasNoErrors();
    $job = Queue::pushed(ArmApprovalsJob::class)->last();
    $job->handle();

    return ActionRun::findOrFail($job->actionRunId);
}

it('shows the page from stored data and queues the GitHub reads', function () {
    $this->get(route('repos.approvals.show', $this->repository))->assertInertia(fn (Assert $page) => $page
        ->component('Repositories/Approvals')
        ->where('header.approval', ['level' => 1, 'mode' => 'off'])
        ->where('approval', ['level' => 1, 'mode' => 'shadow', 'changedBy' => null, 'changedAt' => null])
        ->where('requiredChecks.state', 'loading')
        ->where('repositoryHolds.state', 'loading')
        ->where('repositoryHolds.data', null)
        ->where('concernsPullRequest.state', 'loading')
        ->where('actionRuns', []));

    foreach (['required-checks', 'concerns-pr'] as $read) {
        Queue::assertPushed(RefreshRemoteReadJob::class, fn (RefreshRemoteReadJob $job): bool => $job->key === "repo:{$this->repository->id}:{$read}");
    }
});

it('shows the required checks and repository holds once GitHub is read', function (bool|int $protection, string $state, ?array $checks, ?array $holds) {
    fakeYakFiles([]);
    repositorySettingsBranch($protection);
    Exceptions::fake();

    $this->get(route('repos.approvals.show', $this->repository));
    runPushedJobs(RefreshRemoteReadJob::class);

    $this->get(route('repos.approvals.show', $this->repository))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('requiredChecks.state', $state)
        ->where('requiredChecks.data', fn ($data): bool => ($data === null ? null : [$data['present'], $data['names']]) === $checks)
        ->where('repositoryHolds.data', $holds)
        ->where('concernsPullRequest.data', fn ($data): bool => $state !== 'ready' || $data['pullRequest'] === null));
})->with([
    'protected' => [true, 'ready', [true, ['ci']], [ReviewApprovalPolicy::CONCERNS_MISSING]],
    'GitHub fails' => [500, 'unreachable', null, null],
]);

it('lists the concerns of the concerns file or says that it is missing', function (bool $hasFile, string $state) {
    fakeYakFiles($hasFile ? ['risk-profile.yml' => concernsYaml()] : []);

    $this->get(route('repos.approvals.show', $this->repository))->assertInertia(fn (Assert $page) => $page
        ->where('concerns.state', $state)
        ->where('concerns.items', fn ($items): bool => $hasFile ? $items[0]['name'] === 'Customer charges and Stripe writes' : count($items) === 0));
})->with([[true, 'ready'], [false, 'missing']]);

it('saves a shadow level at once and records who changed it', function () {
    $this->put(route('repos.approvals.update', $this->repository), ['level' => 3, 'mode' => 'shadow'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'DEFCON 3 ROUND HOUSE, shadow is live.');

    expect($this->repository->fresh())
        ->approval_level->toBe(3)
        ->approval_mode->toBe('shadow')
        ->approval_changed_by_user_id->toBe($this->user->id)
        ->approval_changed_at->not->toBeNull();
});

it('stores level 1 as shadow', function () {
    $this->repository->setApproval(4, 'enforce', null);

    $this->put(route('repos.approvals.update', $this->repository), ['level' => 1, 'mode' => 'enforce'])
        ->assertSessionHas('success', 'DEFCON 1 COCKED PISTOL, check only is live.');

    expect($this->repository->fresh())->approval_level->toBe(1)->approval_mode->toBe('shadow');
});

it('refuses a level or mode that does not exist', function () {
    $this->put(route('repos.approvals.update', $this->repository), ['level' => 6, 'mode' => 'off'])->assertSessionHasErrors(['level', 'mode']);
});

it('queues one branch protection check for each level asked to arm', function () {
    foreach ([2, 2, 3] as $level) {
        $this->put(route('repos.approvals.update', $this->repository), ['level' => $level, 'mode' => 'enforce'])->assertSessionHasNoErrors();
    }

    Queue::assertPushed(ArmApprovalsJob::class, 2);
    expect(ActionRun::orderBy('kind')->pluck('status', 'kind')->all())->toBe(['arm-approvals:2' => 'pending', 'arm-approvals:3' => 'pending'])
        ->and($this->repository->fresh()->approval_level)->toBe(1);
});

it('arms when the branch has required checks', function () {
    repositorySettingsBranch(true);

    $run = repositorySettingsArm($this->repository);

    expect($run->status)->toBe('done')
        ->and($run->result['message'])->toBe('DEFCON 2 FAST PACE, armed is live.')
        ->and($this->repository->fresh())
        ->approval_level->toBe(2)
        ->approval_mode->toBe('enforce')
        ->approval_changed_by_user_id->toBe($this->user->id);
});

it('stays unarmed when the protection is missing or unreadable', function (bool|int $protection, string $message) {
    repositorySettingsBranch($protection);
    Exceptions::fake();
    $this->repository->setApproval(2, 'shadow', null);

    $run = repositorySettingsArm($this->repository);

    expect($run->status)->toBe('failed')
        ->and($run->message)->toBe($message)
        ->and($this->repository->fresh())
        ->approval_level->toBe(2)
        ->approval_mode->toBe('shadow')
        ->approval_changed_by_user_id->toBeNull();
})->with([
    'no required checks' => [false, 'Arming is locked: main has no required status checks.'],
    'not allowed to read' => [403, 'Could not check branch protection on GitHub. Try again.'],
    'GitHub fails' => [500, 'Could not check branch protection on GitHub. Try again.'],
]);

it('arms on a second try after GitHub failed', function () {
    configureFakeGitHubApp();
    $isDown = true;
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => function (Request $request) use (&$isDown) {
        return match (true) {
            $isDown => Http::response([], 500),
            str_contains($request->url(), '/rules/') => Http::response([]),
            default => Http::response(['protection' => ['enabled' => true, 'required_status_checks' => ['enforcement_level' => 'everyone', 'contexts' => ['ci']]]]),
        };
    }]);
    Exceptions::fake();
    $first = repositorySettingsArm($this->repository);

    $isDown = false;
    $second = repositorySettingsArm($this->repository);

    expect([$first->status, $second->status])->toBe(['failed', 'done'])
        ->and($second->id)->not->toBe($first->id)
        ->and($this->repository->fresh()->approval_mode)->toBe('enforce');
});

it('does not arm when the settings changed while it waited on GitHub', function () {
    repositorySettingsBranch(true);
    $this->put(route('repos.approvals.update', $this->repository), ['level' => 2, 'mode' => 'enforce']);
    $this->repository->setApproval(3, 'shadow', $this->user);

    runPushedJobs(ArmApprovalsJob::class);

    expect(ActionRun::sole())->status->toBe('failed')->message->toBe('The approval settings changed meanwhile.')
        ->and($this->repository->fresh())->approval_level->toBe(3)->approval_mode->toBe('shadow');
});

it('lets an armed repository tighten without asking GitHub', function () {
    $this->repository->setApproval(5, 'enforce', null);

    $this->put(route('repos.approvals.update', $this->repository), ['level' => 2, 'mode' => 'enforce'])->assertSessionHasNoErrors();

    Queue::assertNothingPushed();
    expect($this->repository->fresh())->approval_level->toBe(2)->approval_mode->toBe('enforce');
});

it('counts the shadow decisions of the last 14 days at the live level', function () {
    $this->repository->setApproval(2, 'shadow', null);
    foreach ([
        ['shadow', 2, 'APPROVE', 1],
        ['enforce', 2, 'APPROVE', 1],
        ['shadow', 2, 'COMMENT', 1],
        ['shadow', 2, 'APPROVE', 20],
        ['off', 2, 'APPROVE', 1],
        ['shadow', 4, 'APPROVE', 1],
    ] as [$mode, $level, $candidate, $daysAgo]) {
        PrReview::factory()->create([
            'repo' => $this->repository->slug,
            'risk_assessment' => ['mode' => $mode, 'level' => $level, 'candidate' => $candidate, 'reasons' => $candidate === 'COMMENT' ? ['Always needs a human: Customer charges'] : []],
            'created_at' => now()->subDays($daysAgo),
        ]);
    }

    $this->get(route('repos.approvals.show', $this->repository))->assertInertia(fn (Assert $page) => $page
        ->where('shadow.reviews', 3)
        ->where('shadow.wouldApprove', 2)
        ->where('shadow.heldByConcern', 1)
        ->has('shadow.recent', 2));
});

it('names no changer after that user is deleted', function () {
    $changer = User::factory()->create();
    $this->repository->setApproval(3, 'shadow', $changer);
    $changer->delete();

    $this->get(route('repos.approvals.show', $this->repository))->assertInertia(fn (Assert $page) => $page
        ->where('approval.changedBy', null)
        ->whereNot('approval.changedAt', null));
});

it('starts a repository at level 1 and ignores an approval block in .yak/config.yml', function () {
    fakeYakFiles(['config.yml' => "version: 1\nreview:\n  approval:\n    mode: enforce\n"]);
    $repository = $this->repository->refresh();

    expect($repository->approvalLevel())->toBe(1)
        ->and($repository->approvalMode())->toBe('off')
        ->and($repository->settings()->reviewPolicy()['mode'])->toBe('off');
});

it('ignores approval keys sent with the repository form', function () {
    $this->patch(route('repos.update', $this->repository), ['pr_review_policy' => ['mode' => 'enforce', 'blocked_paths' => ['app/Billing/**']]])
        ->assertSessionHasNoErrors();

    expect($this->repository->fresh())->approvalMode()->toBe('off')->reviewPolicy()->blocked_paths->toBe([]);
});

it('refuses a level or mode the model does not know', function () {
    expect(fn () => $this->repository->setApproval(6, 'shadow', null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->repository->setApproval(3, 'off', null))->toThrow(InvalidArgumentException::class);
});

it('sets the level from the command in shadow mode', function () {
    $this->artisan('yak:approval-level', ['slug' => $this->repository->slug, 'level' => 5])->assertSuccessful();

    expect($this->repository->fresh())->approvalLevel()->toBe(5)->approvalMode()->toBe('shadow');
});
