<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\CoOwnerRequest;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => $this->withoutVite());

it('shares the person, their threads, the counts and the upload limits', function () {
    $user = User::factory()->create(['name' => 'Priya Nair', 'has_seen_setup_card_at' => now()]);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    Thread::factory()->private()->create(['title' => 'Secret plan']);
    YakTask::factory()->create(['status' => TaskStatus::Running]);
    YakTask::factory()->create(['status' => TaskStatus::Success]);
    config(['yak.attachments.max_files' => 3, 'yak.attachments.max_file_kb' => 2]);

    $response = $this->actingAs($user)->get(route('threads.log'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('auth.user', ['id' => $user->id, 'name' => 'Priya Nair', 'email' => $user->email, 'initials' => 'PN', 'isAdmin' => false])
        ->has('threadList.threads', 1)
        ->where('threadList.threads.0.id', $thread->public_id)
        ->where('nav.needsYouCount', 0)
        ->where('nav.activeTaskCount', 1)
        ->where('attachmentLimits', ['maxFiles' => 3, 'maxFileBytes' => 2048])
        ->where('flash.success', null)
        ->where('flash.id', null)
        ->where('embed', null)
        ->whereNot('operationsPanel', null));

    expect($response->getContent())->not->toContain('Secret plan');
    $this->get(route('threads.new'))->assertInertia(fn (Assert $page) => $page->where('operationsPanel', null));
});

it('shares nothing about people or threads with a guest', function () {
    $shared = (new HandleInertiaRequests)->share(Request::create('/login'));

    expect($shared['auth']['user'])->toBeNull()
        ->and(value($shared['setup']))->toBeNull()
        ->and($shared['threadList']())->toBeNull()
        ->and($shared['nav']())->toBe(['activeTaskCount' => 0, 'needsYouCount' => 0]);
});

it('counts the threads and tasks that need the person in the header', function () {
    $user = User::factory()->create(['has_seen_setup_card_at' => now()]);
    needyTask($user, 'Retry failed uploads', Thread::factory()->create(['created_by_user_id' => $user->id]));
    needyTask($user, 'Pick a retry policy');

    $this->actingAs($user)->get(route('threads.log'))->assertInertia(fn (Assert $page) => $page->where('nav.needsYouCount', 2));
});

it('counts a task inside an open thread once', function () {
    ['user' => $user] = needsYouWorld();

    $this->actingAs($user)->get(route('threads.log'))->assertInertia(fn (Assert $page) => $page->where('nav.needsYouCount', 5));
});

it('counts a co-owner request once for the person who was asked', function () {
    $user = User::factory()->create(['has_seen_setup_card_at' => now()]);
    $task = YakTask::factory()->awaitingCoOwner()->create(['repo' => 'Acme/acme']);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [$user->id], 'status' => CoOwnerRequestStatus::Pending]);

    $this->actingAs($user)->get(route('threads.log'))->assertInertia(fn (Assert $page) => $page->where('nav.needsYouCount', 1));
});
