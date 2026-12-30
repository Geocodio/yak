<?php

use App\Enums\StepHoldAnswer;
use App\Enums\StepHoldKind;
use App\Http\Resources\StepHoldData;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\TurnOrigin;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

beforeEach(function () {
    freezeTestClock();
});

it('lets only a writer answer an open step and says who was told about a turn nobody typed', function () {
    $repository = Repository::factory()->create();
    $dana = User::factory()->create(['github_id' => 801, 'name' => 'Dana Park']);
    $sam = User::factory()->create(['github_id' => 802, 'name' => 'Sam Lee']);
    $thread = Thread::factory()->create(['repo' => $repository->slug, 'owner_user_id' => $dana->id, 'created_by_user_id' => $dana->id]);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $dana), 'write');
    $run = TaskRun::factory()->create(['thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'sentry', 'author_user_id' => null]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'tool_name' => 'mcp__github__add_comment', 'tool_input' => ['owner' => 'acme', 'body' => 'Rounds once, after tax.'], 'answer' => StepHoldAnswer::AllowOnce, 'answered_by_user_id' => $dana->id, 'answered_at' => now()]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id]);

    [$answered, $open] = StepHoldData::for($thread, $dana);

    expect($answered)->toMatchArray(['command' => null, 'inputs' => [
        ['label' => 'Tool', 'value' => 'Github: add comment', 'isCode' => false],
        ['label' => 'Owner', 'value' => 'acme', 'isCode' => false],
        ['label' => 'Body', 'value' => 'Rounds once, after tax.', 'isCode' => false],
    ], 'answer' => 'allow_once', 'canAnswer' => false, 'notified' => null])
        ->and($answered['answeredBy']['name'])->toBe('Dana Park')
        ->and($open)->toMatchArray(['command' => 'npm publish', 'inputs' => [], 'canAnswer' => true, 'notified' => ['originLabel' => 'a Sentry alert', 'ownerName' => 'Dana']])
        ->and(array_column($open['answerers'], 'firstName'))->toBe(['Dana'])
        ->and(array_keys($open['answerers'][0]))->toBe(['id', 'name', 'firstName', 'initials', 'avatarUrl', 'colour'])
        ->and(array_keys($answered['answeredBy']))->toBe(['id', 'name', 'firstName', 'initials', 'avatarUrl', 'colour'])
        ->and(StepHoldData::for($thread, $sam)[1]['canAnswer'])->toBeFalse();
});

it('sends a long shell command whole, and every field of another tool by name', function () {
    $thread = Thread::factory()->create();
    $command = 'echo ' . str_repeat('a', 5000) . ' tail-end';
    StepHold::factory()->create(['thread_id' => $thread->id, 'tool_input' => ['command' => $command, 'description' => 'Print']]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'tool_name' => 'WebFetch', 'tool_input' => ['url' => 'https://203.0.113.7/rates']]);

    [$shell, $fetch] = StepHoldData::for($thread, User::factory()->create());

    expect($shell['command'])->toBe($command)
        ->and($fetch['command'])->toBeNull()
        ->and($fetch['inputs'])->toBe([['label' => 'Tool', 'value' => 'WebFetch', 'isCode' => false], ['label' => 'URL', 'value' => 'https://203.0.113.7/rates', 'isCode' => false]]);
});

it('names a step nobody described after its tool and shows every kind of input', function () {
    $thread = Thread::factory()->create();
    $nested = ['filter' => ['state' => 'open'], 'note' => str_repeat('a', 60)];
    StepHold::factory()->create(['thread_id' => $thread->id, 'tool_name' => 'mcp__yak__merge_pull_request', 'title' => 'mcp__yak__merge_pull_request', 'tool_input' => ['repo' => 'acme/shop', 'after_push' => true, 'cancel' => false, 'method' => null]]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'tool_name' => 'mcp__linear__save_issue', 'title' => null, 'tool_input' => ['issueId' => 'SHOP-42', 'body' => '', 'estimate' => 3, 'labels' => ['bug'], 'query' => $nested]]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'tool_name' => 'mcp__linear__list_teams', 'title' => null, 'tool_input' => []]);

    [$merge, $issue, $teams] = StepHoldData::for($thread, User::factory()->create());

    expect($merge['title'])->toBe('Merge pull request')
        ->and(array_column($merge['inputs'], 'value', 'label'))->toBe(['Repo' => 'acme/shop', 'After push' => 'Yes', 'Cancel' => 'No', 'Method' => 'None'])
        ->and($issue['title'])->toBe('Linear: save issue')
        ->and(array_column($issue['inputs'], 'value', 'label'))->toBe(['Issue ID' => 'SHOP-42', 'Body' => 'Empty', 'Estimate' => '3', 'Labels' => '["bug"]', 'Query' => json_encode($nested, JSON_PRETTY_PRINT)])
        ->and(array_column($issue['inputs'], 'isCode'))->toBe([false, false, false, true, true])
        ->and($teams)->toMatchArray(['title' => 'Linear: list teams', 'command' => null, 'inputs' => []]);
});

it('reads the category of the safety check as words', function (?string $reason, ?string $shown) {
    $thread = Thread::factory()->create();
    StepHold::factory()->create(['thread_id' => $thread->id, 'reason' => $reason]);

    expect(StepHoldData::for($thread, User::factory()->create())[0]['reason'])->toBe($shown);
})->with([
    'only a category' => ['[Destructive or Unwanted Actions]', 'Destructive or unwanted actions'],
    'a category and a reason' => ['[PII Exfiltration] Sends names to an outside address', 'PII exfiltration: Sends names to an outside address'],
    'plain words' => ['Publishes to a registry', 'Publishes to a registry'],
    'none' => [null, null],
]);

it('shows the flags set on a shell command under it', function () {
    $thread = Thread::factory()->create();
    StepHold::factory()->create(['thread_id' => $thread->id, 'tool_name' => 'Bash', 'tool_input' => ['command' => 'npm run serve', 'run_in_background' => true, 'timeout' => 600000, 'dangerouslyDisableSandbox' => false, 'description' => 'Serve']]);

    expect(StepHoldData::for($thread, User::factory()->create())[0]['command'])->toBe("npm run serve\nrun_in_background: true\ntimeout: 600000");
});

it('carries every open step and only the latest answered ones', function () {
    $thread = Thread::factory()->create();
    StepHold::factory()->count(StepHoldData::ANSWERED_SHOWN + 3)->create(['thread_id' => $thread->id, 'answer' => StepHoldAnswer::AllowOnce, 'answered_at' => now()]);
    $open = StepHold::factory()->create(['thread_id' => $thread->id]);

    $rows = StepHoldData::for($thread, User::factory()->create());

    expect($rows)->toHaveCount(StepHoldData::ANSWERED_SHOWN + 1)->and(end($rows)['id'])->toBe($open->public_id);
});

it('has no footer for a turn a person started', function () {
    [$thread, $run] = runningTurnFor();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'dashboard', 'author_user_id' => User::factory()->create()->id]);

    expect(TurnOrigin::for($thread)->isPerson())->toBeTrue()
        ->and(TurnOrigin::footer($thread))->toBeNull();
});

it('names the origin and the notified owner when no person started the turn', function (string $source, string $label) {
    [$thread, $run] = runningTurnFor();
    $owner = User::factory()->create(['name' => 'Dana Scully']);
    $thread->forceFill(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id])->save();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => $source]);

    expect(TurnOrigin::for($thread)->label())->toBe($label)
        ->and(TurnOrigin::footer($thread->fresh()))->toBe("Started by {$label} · Dana notified");
})->with([
    'sentry' => ['sentry', 'a Sentry alert'],
    'automation' => ['automation', 'an automation'],
    'review' => ['github_review', 'a review request'],
    'system' => ['system', 'Yak'],
]);

it('names the root owner who is notified, not the thread creator', function () {
    [$thread, $run] = runningTurnFor();
    $creator = User::factory()->create(['name' => 'Sam Rivera']);
    $owner = User::factory()->create(['name' => 'Dana Scully']);
    $thread->forceFill(['created_by_user_id' => $creator->id, 'owner_user_id' => $owner->id])->save();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'sentry']);

    expect(TurnOrigin::footer($thread->fresh()))->toBe('Started by a Sentry alert · Dana notified');
});

it('offers no answer for a blocked step, and says when access is still being checked only for open ones', function () {
    $repository = Repository::factory()->create();
    $dana = User::factory()->create(['github_id' => 803]);
    $thread = Thread::factory()->create(['repo' => $repository->slug, 'owner_user_id' => $dana->id]);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $dana), 'write');
    StepHold::factory()->create(['thread_id' => $thread->id, 'kind' => StepHoldKind::Blocked]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'answerable_by' => 'pending']);
    StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => StepHoldAnswer::Ended, 'answered_at' => now()]);

    $rows = StepHoldData::for($thread, $dana);

    expect(array_column($rows, 'canAnswer'))->toBe([false, false, false])
        ->and(array_column($rows, 'isCheckingAccess'))->toBe([true, true, false]);

    StepHold::query()->where('answerable_by', 'pending')->update(['answerable_by' => 'writers']);
    expect(array_column(StepHoldData::for($thread, $dana), 'canAnswer'))->toBe([false, true, false]);
});
