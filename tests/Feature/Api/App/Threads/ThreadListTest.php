<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Models\CoOwnerRequest;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\ContractFixture;

it('lists threads with task items, the newest first, and the shared count', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    $user = User::factory()->create(['name' => 'Test person']);
    $thread = Thread::factory()->create(['title' => 'Retry failed uploads', 'repo' => 'example/api', 'created_by_user_id' => $user->id, 'last_activity_at' => now()->subHour()]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $user->id]);
    $task = YakTask::factory()->create(['description' => 'Pick a retry policy', 'thread_id' => null, 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $user->id, 'updated_at' => now()]);

    $response = $this->getJson('/api/app/v1/threads', phoneHeadersFor($user))->assertOk()
        ->assertJsonPath('needsYouCount', 2)
        ->assertJsonPath('needsYou.0.type', 'task')
        ->assertJsonPath('needsYou.0.taskId', $task->public_id)
        ->assertJsonPath('needsYou.1.type', 'thread')
        ->assertJsonPath('needsYou.1.id', $thread->public_id)
        ->assertJsonPath('needsYou.1.needsYouReason', 'question');
    ContractFixture::assertMatches('app', 'threads', $response->json(), ['needsYou.*.id', 'needsYou.*.taskId']);
});

it('keeps the count the same under every filter and search, and never lists the private thread of somebody else', function () {
    ['user' => $user] = needsYouWorld();
    $private = privateThreadOf(User::factory()->create(), ['title' => 'Quiet plan']);
    YakTask::factory()->awaitingClarification()->create(['thread_id' => $private->id, 'started_by_user_id' => $user->id]);
    // Asked to decide on work in that thread, which the person still cannot open.
    $asked = YakTask::factory()->awaitingCoOwner()->create(['thread_id' => $private->id, 'description' => 'Quiet plan decision']);
    CoOwnerRequest::factory()->create(['task_id' => $asked->id, 'asked_user_ids' => [$user->id]]);
    $headers = phoneHeadersFor($user);

    foreach (['', '?filter=mine', '?filter=yak', '?filter=everyone', '?filter=closed', '?search=zzz'] as $query) {
        $response = $this->getJson('/api/app/v1/threads' . $query, $headers)->assertOk()->assertJsonPath('needsYouCount', 5);

        expect($response->getContent())->not->toContain('Quiet plan');
    }

    $this->getJson('/api/app/v1/me', $headers)->assertOk()->assertJsonPath('needsYouCount', 5);
});

it('searches titles and sub-thread titles, takes blank as no search and wildcards literally, and refuses bad input', function () {
    $user = User::factory()->create();
    Thread::factory()->create(['title' => 'Retry failed uploads', 'created_by_user_id' => $user->id]);
    $tidy = Thread::factory()->create(['title' => 'Tidy the README', 'created_by_user_id' => $user->id]);
    $child = Thread::factory()->child($tidy)->create(['title' => 'Fix upload timeouts', 'created_by_user_id' => $user->id]);
    Thread::factory()->create(['title' => 'Unrelated', 'created_by_user_id' => $user->id]);
    $headers = phoneHeadersFor($user);

    $rows = collect($this->getJson('/api/app/v1/threads?search=upload', $headers)->assertOk()->json('threads'));

    expect($rows->pluck('title')->sort()->values()->all())->toBe(['Retry failed uploads', 'Tidy the README'])
        ->and($rows->firstWhere('title', 'Tidy the README')['children'][0]['id'])->toBe($child->public_id);

    $this->getJson('/api/app/v1/threads?search=%20%20', $headers)->assertOk()->assertJsonCount(3, 'threads');
    $this->getJson('/api/app/v1/threads?search=100%25_', $headers)->assertOk()->assertJsonCount(0, 'threads');
    $this->getJson('/api/app/v1/threads?filter=all&search=' . str_repeat('a', 101), $headers)
        ->assertStatus(422)
        ->assertJsonPath('error', 'validation_failed')
        ->assertJsonStructure(['details' => ['errors' => ['filter', 'search']]]);
});

it('answers an empty list for a new person and names the filters in me', function () {
    $headers = phoneHeadersFor(User::factory()->create());

    $this->getJson('/api/app/v1/threads', $headers)->assertOk()
        ->assertExactJson(['starred' => [], 'needsYou' => [], 'threads' => [], 'needsYouCount' => 0, 'attentionCount' => 0, 'hasAnyThreads' => false, 'facets' => ['sources' => [], 'starters' => [], 'repos' => []], 'reviewCount' => 0, 'needsGitHubLink' => true, 'gitHubLinkPath' => '/settings/profile']);
    $this->getJson('/api/app/v1/me', $headers)->assertOk()->assertJsonPath('threadFilters', ['mine', 'yak', 'everyone', 'closed', 'review']);
});

it('shows the step of each sub-thread without more queries for more of them', function () {
    $user = User::factory()->create();
    $root = Thread::factory()->create(['title' => 'Move search', 'created_by_user_id' => $user->id]);
    Thread::factory()->child($root)->create(['title' => 'Backfill', 'current_step' => 'Writing the migration', 'created_by_user_id' => $user->id]);
    Thread::factory()->child($root)->create(['title' => 'Read settings', 'current_step' => null, 'created_by_user_id' => $user->id]);
    $headers = phoneHeadersFor($user);
    $this->getJson('/api/app/v1/threads', $headers)->assertOk();
    DB::enableQueryLog();
    $this->getJson('/api/app/v1/threads', $headers)->assertOk();
    $withTwo = count(DB::getQueryLog());

    Thread::factory()->child($root)->count(3)->create(['current_step' => 'Running tests', 'created_by_user_id' => $user->id]);
    DB::flushQueryLog();
    $response = $this->getJson('/api/app/v1/threads', $headers)->assertOk();

    $row = collect($response->json('threads'))->firstWhere('title', 'Move search');
    expect($row['step'])->toBeNull()
        ->and($row['children'][0]['step'])->toBe('Writing the migration')
        ->and($row['children'][1]['step'])->toBeNull()
        ->and(count(DB::getQueryLog()))->toBe($withTwo);
});

it('filters by source and starter, returns the facets and leaves task items out of a filtered list', function () {
    $user = User::factory()->create();
    $slack = Thread::factory()->create(['source' => ThreadSource::Slack, 'created_by_user_id' => $user->id]);
    Thread::factory()->create(['source' => ThreadSource::Linear, 'created_by_user_id' => $user->id]);
    YakTask::factory()->awaitingClarification()->create(['thread_id' => null, 'started_by_user_id' => $user->id]);
    $headers = phoneHeadersFor($user);

    $response = $this->getJson('/api/app/v1/threads?filter=everyone&sources[]=slack&starters[]=user:' . $user->id, $headers)->assertOk()
        ->assertJsonCount(1, 'threads')
        ->assertJsonPath('threads.0.id', $slack->public_id)
        ->assertJsonPath('threads.0.source.key', 'slack')
        ->assertJsonPath('threads.0.starter.key', 'user:' . $user->id)
        ->assertJsonCount(2, 'facets.sources');

    expect(array_keys($response->json('threads.0')))->toContain('isUnread');
    $this->getJson('/api/app/v1/threads', $headers)->assertOk()->assertJsonPath('needsYou.0.type', 'task');
    $this->getJson('/api/app/v1/threads?sources[]=slack', $headers)->assertOk()->assertJsonCount(0, 'needsYou');
    $this->getJson('/api/app/v1/threads?starters[]=user:' . $user->id, $headers)->assertOk()->assertJsonCount(0, 'needsYou');
    $this->getJson('/api/app/v1/threads?sources=slack', $headers)->assertUnprocessable();
});

it('tells the apps about an unseen finished thread through the unseen reason', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'repo' => 'Acme/acme']);
    $child = Thread::factory()->child($thread)->create(['created_by_user_id' => $user->id, 'repo' => 'Acme/acme']);

    foreach ([$thread, $child] as $finished) {
        $task = YakTask::factory()->create(['thread_id' => $finished->id]);
        TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $finished->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()->subHour()]);
    }

    $this->getJson('/api/app/v1/threads', phoneHeadersFor($user))->assertOk()
        ->assertJsonCount(0, 'needsYou')
        ->assertJsonPath('needsYouCount', 0)
        ->assertJsonPath('threads.0.id', $thread->public_id)
        ->assertJsonPath('threads.0.isUnread', true)
        ->assertJsonPath('threads.0.needsYouReason', 'unseen')
        ->assertJsonPath('threads.0.needsYouLabel', 'Finished, not seen yet')
        ->assertJsonPath('threads.0.children.0.needsYouReason', 'unseen');

    expect(ThreadList::for($user)['threads'][0]['needsYouReason'])->toBeNull();
});

it('counts a co-owner request once and shows it as a task item and as a thread row', function () {
    $user = User::factory()->create();
    $task = YakTask::factory()->awaitingCoOwner()->create(['repo' => 'Acme/acme']);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [$user->id], 'status' => CoOwnerRequestStatus::Pending]);
    $thread = Thread::query()->findOrFail($task->fresh()->thread_id);

    $items = collect($this->getJson('/api/app/v1/threads', phoneHeadersFor($user))->assertOk()->assertJsonPath('needsYouCount', 1)->json('needsYou'))->keyBy('type');

    expect($items)->toHaveCount(2)
        ->and($items['task']['taskId'])->toBe($task->public_id)
        ->and($items['task']['threadId'])->toBe($thread->public_id)
        ->and($items['task']['needsYouReason'])->toBe('co_owner')
        ->and($items['thread']['id'])->toBe($thread->public_id)
        ->and($items['thread']['needsYouReason'])->toBe('co_owner');
});
