<?php

use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Http\Resources\Redesign\ThreadChecklistData;
use App\Models\ThreadRepository;
use App\Models\ThreadWalkthrough;
use App\Models\User;
use App\Services\Plans\PlanChecklist;
use App\Services\Threads\ThreadParticipants;

require_once __DIR__ . '/../../Support/PlanFamilyHelpers.php';

it('stores who ticked a box first and clears it again', function () {
    $thread = planParent();
    $checklist = app(PlanChecklist::class);
    $checklist->set($thread, ['items' => [['text' => 'Send an invite on the preview', 'target' => 'preview'], ['text' => 'Read the diff', 'target' => 'files']]]);
    [$priya, $sam] = [User::factory()->create(['name' => 'Priya Shah']), User::factory()->create(['name' => 'Sam Lee'])];
    $items = fn (): array => ThreadChecklistData::for($thread->refresh(), $sam);
    app(ThreadParticipants::class)->record($thread, $priya);
    app(ThreadParticipants::class)->record($thread, $sam);

    $checklist->tick($thread, 1, true, $priya);
    $checklist->tick($thread, 1, true, $sam);
    // There is no third box.
    $checklist->tick($thread, 3, true, $sam);

    expect(array_column($items(), 'isDone'))->toBe([true, false])
        ->and(array_column($items(), 'doneBy'))->toBe(['Priya Shah', null])
        ->and(array_column($items(), 'position'))->toBe([1, 2])
        ->and(threadActions($thread))->toBe(['Priya Shah checklist.ticked']);

    $checklist->tick($thread, 1, false, $sam);

    expect($items()[0])->toMatchArray(['isDone' => false, 'doneBy' => null])
        ->and(threadActions($thread))->toBe(['Priya Shah checklist.ticked', 'Sam Lee checklist.cleared']);
});

it('gives an item a button only when its page exists', function () {
    $thread = planParent();
    app(PlanChecklist::class)->set($thread, ['items' => [
        ['text' => 'Open the pull request', 'target' => 'pull_request'],
        ['text' => 'Watch the video', 'target' => 'walkthrough'],
        ['text' => 'Answer the question', 'target' => 'question'],
    ]]);
    $hrefs = fn (): array => array_column(ThreadChecklistData::for($thread->refresh(), User::factory()->create()), 'href');

    expect($hrefs())->toBe([null, null, null]);

    ThreadRepository::query()->where('thread_id', $thread->id)->update(['pull_request_url' => 'https://github.com/acme/app/pull/3', 'pull_request_number' => 3]);
    $thread->forceFill(['open_questions' => [['text' => 'Which one?']]])->save();
    ThreadWalkthrough::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->headTask()->id]);

    expect($hrefs())->toBe(['https://github.com/acme/app/pull/3', route('walkthroughs.show', $thread->headTask()), '#question']);
});

it('points each item at the sub-thread that did the work and ends with the last open pull request', function () {
    ['parent' => $parent, 'children' => ['api' => $api, 'site' => $site]] = builtPlan();
    ThreadRepository::query()->where('thread_id', $site->id)->update(['repo' => 'acme/website']);
    $api->forceFill(['sandbox_state' => ThreadSandboxState::Destroyed])->save();
    app(PlanChecklist::class)->set($parent, ['items' => [
        ['text' => 'Read the page', 'target' => 'files', 'repo' => 'acme/website'],
        ['text' => 'Open the preview', 'target' => 'preview'],
        ['text' => 'Read the API', 'target' => 'files'],
    ]]);
    $viewer = User::factory()->create();
    $items = fn (): array => ThreadChecklistData::for($parent->refresh(), $viewer);

    expect(array_column($items(), 'threadId'))->toBe([$site->public_id, $site->public_id, $api->public_id])
        ->and(array_column($items(), 'href'))->toBe(['#files', '#preview', '#files']);

    ThreadRepository::query()->where('thread_id', $api->id)->update(['pull_request_state' => 'merged']);
    expect($items())->toHaveCount(3);

    ThreadRepository::query()->where('thread_id', $site->id)->update(['pull_request_state' => 'closed']);
    expect($items())->toBe([]);
});

it('keeps the list while a part still works on its pull request after the others are merged', function () {
    ['parent' => $parent, 'children' => ['api' => $api, 'site' => $site]] = builtPlan(hasPullRequests: false);
    app(PlanChecklist::class)->set($parent, ['items' => [['text' => 'Read the page', 'target' => 'files']]]);
    $viewer = User::factory()->create();
    ThreadRepository::query()->where('thread_id', $api->id)->update(['pull_request_url' => 'https://github.com/acme/app/pull/1', 'pull_request_number' => 1, 'pull_request_state' => 'merged']);

    expect(ThreadChecklistData::for($parent->refresh(), $viewer))->toHaveCount(1);

    // The other part turns out to have needed no change.
    ThreadRepository::query()->where('thread_id', $site->id)->update(['last_pushed_sha' => null]);
    $site->tasks()->update(['status' => TaskStatus::Success]);

    expect(ThreadChecklistData::for($parent->refresh(), $viewer))->toBe([]);
});
