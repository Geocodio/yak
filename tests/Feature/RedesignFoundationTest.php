<?php

use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionKind;
use App\Enums\ThreadSource;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Models\ConnectionCredential;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Services\Connections\ThreadConnections;
use App\Services\Threads\PullRequests\MergeOrder;
use Illuminate\Support\Facades\DB;

it('builds the plan, parts and thread links', function () {
    $plan = ThreadPlan::factory()->started()->create();
    $part = ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id, 'child_thread_id' => Thread::factory()->child($plan->thread)->create()->id]);

    expect($plan->isStarted())->toBeTrue()
        ->and($plan->parts)->toHaveCount(1)
        ->and($plan->thread->plan->is($plan))->toBeTrue()
        ->and($part->childThread->planPart->is($part))->toBeTrue();
});

it('builds connections with their states and keeps secrets out of arrays', function () {
    $connection = Connection::factory()->sensitive()->personal()->linear()->create(['oauth_client' => ['id' => 'client-1']]);
    $credential = ConnectionCredential::factory()->create(['connection_id' => $connection->id]);

    expect($connection->is_sensitive)->toBeTrue()
        ->and($connection->account_mode)->toBe(ConnectionAccountMode::Personal)
        ->and($connection->kind)->toBe(ConnectionKind::Linear)
        ->and($connection->oauth_client)->toBe(['id' => 'client-1'])
        ->and($connection->toArray())->not->toHaveKey('oauth_client')
        ->and($credential->toArray())->not->toHaveKey('secret')
        ->and(DB::table('connection_credentials')->where('id', $credential->id)->value('secret'))->not->toContain('example-token');

    ConnectionCall::factory()->create(['connection_id' => $connection->id]);
    ThreadConnectionUse::factory()->create(['connection_id' => $connection->id]);
    ThreadConnectionRequest::factory()->create(['connection_id' => $connection->id]);

    expect($connection->calls)->toHaveCount(1);
});

it('lets everybody use a shared connection and only chosen people use a chosen one', function () {
    $person = User::factory()->create();
    $access = app(ConnectionAccess::class);
    $open = Connection::factory()->create();
    $chosen = Connection::factory()->create(['access' => 'chosen']);

    expect($access->mayUse($person, $open))->toBeTrue()
        ->and($access->mayUse($person, $chosen))->toBeFalse()
        ->and($access->mayUse(null, $chosen))->toBeFalse();

    $chosen->users()->attach($person);

    expect($access->mayUse($person, $chosen))->toBeTrue()
        ->and($access->mayUse($person, Connection::factory()->create(['is_active' => false])))->toBeFalse();
});

it('offers no connections to a runner by default', function () {
    expect(app(ThreadConnections::class)->startLine(Thread::factory()->create()))->toBe([]);
});

it('builds automations and their runs', function () {
    $automation = Automation::factory()->active()->check()->create();
    $run = AutomationRun::factory()->quiet()->create(['automation_id' => $automation->id]);
    $result = AutomationRun::factory()->result()->create(['automation_id' => $automation->id]);

    expect($automation->trigger)->toBe(AutomationTrigger::Check)
        ->and($automation->is_draft)->toBeFalse()
        ->and(Automation::factory()->call()->create()->toArray())->not->toHaveKey('call_token_hash')
        ->and(Automation::factory()->time()->create()->is_active)->toBeFalse()
        ->and($run->state)->toBe(AutomationRunState::Quiet)
        ->and($result->headline)->not->toBeNull()
        ->and($automation->runs)->toHaveCount(2);
});

it('knows the workspace repository and the threads that work in it', function () {
    $workspace = Repository::workspace();

    expect(Repository::workspace()->is($workspace))->toBeTrue()
        ->and($workspace->is_workspace)->toBeTrue()
        ->and(Repository::factory()->workspace()->make()->is_workspace)->toBeTrue()
        ->and(Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG])->isWorkspaceOnly())->toBeTrue()
        ->and(Thread::factory()->create()->isWorkspaceOnly())->toBeFalse()
        ->and(ThreadSource::Automation->label())->toBe('Automation');
});

it('lists the repository rows of the whole family in merge order, rows without a pull request included', function () {
    $root = Thread::factory()->create();
    $child = Thread::factory()->child($root)->create(['opens_pull_request' => true]);
    $second = ThreadRepository::factory()->create(['thread_id' => $child->id, 'merge_position' => 2]);
    $first = ThreadRepository::factory()->withPullRequest()->create(['thread_id' => $root->id, 'merge_position' => 1]);

    expect(app(MergeOrder::class)->forStack($child)->pluck('id')->all())->toBe([$first->id, $second->id]);
});
