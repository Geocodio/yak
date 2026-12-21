<?php

use App\Enums\StepHoldAnswer;
use App\Http\Resources\StepHoldData;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;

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

    expect($answered)->toMatchArray(['command' => "mcp__github__add_comment\n{\n    \"owner\": \"acme\",\n    \"body\": \"Rounds once, after tax.\"\n}", 'answer' => 'allow_once', 'canAnswer' => false, 'notified' => null])
        ->and($answered['answeredBy']['name'])->toBe('Dana Park')
        ->and($open)->toMatchArray(['command' => 'npm publish', 'canAnswer' => true, 'notified' => ['originLabel' => 'a Sentry alert', 'ownerName' => 'Dana']])
        ->and(array_column($open['answerers'], 'firstName'))->toBe(['Dana'])
        ->and(StepHoldData::for($thread, $sam)[1]['canAnswer'])->toBeFalse();
});

it('sends a long shell command whole, and the only field of another tool as it is', function () {
    $thread = Thread::factory()->create();
    $command = 'echo ' . str_repeat('a', 5000) . ' tail-end';
    StepHold::factory()->create(['thread_id' => $thread->id, 'tool_input' => ['command' => $command, 'description' => 'Print']]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'tool_name' => 'WebFetch', 'tool_input' => ['url' => 'https://203.0.113.7/rates']]);

    [$shell, $fetch] = StepHoldData::for($thread, User::factory()->create());

    expect($shell['command'])->toBe($command)
        ->and($fetch['command'])->toBe("WebFetch\nhttps://203.0.113.7/rates");
});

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
