<?php

use App\Http\Resources\EarlyWarningData;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadWaits;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->repository = Repository::factory()->create(['slug' => 'o-r', 'github_full_name' => 'o/r']);
    $this->requester = User::factory()->create(['name' => 'Rita Requester']);
    $this->task = YakTask::factory()->create([
        'repo' => 'o-r',
        'started_by_user_id' => $this->requester->id,
        'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown'],
    ]);
});

/** A person linked to GitHub whose access to the repository Yak has cached. */
function tasksG6Colleague(Repository $repository, int $githubId, string $name, ?string $access = 'write'): User
{
    $user = User::factory()->withGitHub($githubId, "person-{$githubId}")->create(['name' => $name]);
    if ($access !== null) {
        RemoteRead::put("co-owner-write-access:{$repository->id}:{$user->github_id}", $access);
    }

    return $user;
}

function tasksG6WarningRun(string $verb): ActionRun
{
    return ActionRun::query()->where('kind', 'like', "early-warning.{$verb}:%")->latest('id')->firstOrFail();
}

it('lets only the requester tag, and only a person with write access', function () {
    $writer = tasksG6Colleague($this->repository, 1, 'Wanda Writer');
    $reader = tasksG6Colleague($this->repository, 2, 'Rex Reader', 'read');
    $tag = fn (User $by, User $who) => $this->actingAs($by)->post(route('threads.co-owner.tag', $this->task->thread), ['user_id' => $who->id])->assertRedirect()->assertSessionHasNoErrors();

    $tag($this->requester, $reader);
    expect(tasksG6WarningRun('tag'))->status->toBe('failed')->result->toBe(['reason' => 'no_write_access']);
    $tag($writer, $writer);
    expect(tasksG6WarningRun('tag'))->status->toBe('failed')->result->toBe(['reason' => 'not_requester'])
        ->and($this->task->fresh()->tagged_co_owner_user_id)->toBeNull();
    $tag($this->requester, $writer);
    expect($this->task->fresh())->tagged_co_owner_user_id->toBe($writer->id)->early_warning->toMatchArray(['state' => 'tagged']);
});

it('declines for the requester only', function () {
    $this->actingAs(User::factory()->create())->post(route('threads.co-owner.decline', $this->task->thread))->assertRedirect();
    expect(tasksG6WarningRun('decline')->status)->toBe('failed')->and($this->task->fresh()->early_warning['state'])->toBe('shown');

    $this->actingAs($this->requester)->post(route('threads.co-owner.decline', $this->task->thread))->assertRedirect();
    expect(tasksG6WarningRun('decline')->status)->toBe('done')->and($this->task->fresh()->early_warning['state'])->toBe('declined');
});

it('asks the new owner once the requester handed the thread on', function (bool $isFromSlack) {
    $owner = User::factory()->create();

    if ($isFromSlack) {
        $this->requester->update(['slack_user_id' => 'U1']);
        $this->task->update(['started_by_user_id' => null, 'slack_user_id' => 'U1']);
    }

    $this->task->thread->update(['owner_user_id' => $owner->id, 'former_owner_ids' => [$this->requester->id]]);
    $waits = fn (User $viewer): bool => ThreadWaits::for(collect([$this->task->thread->fresh()]), $viewer)[$this->task->thread_id]['isForViewer'];

    expect([$waits($this->requester), $waits($owner)])->toBe([false, true]);

    $this->actingAs($this->requester)->post(route('threads.co-owner.decline', $this->task->thread))->assertRedirect();
    expect(tasksG6WarningRun('decline')->status)->toBe('failed');

    $this->actingAs($owner)->post(route('threads.co-owner.decline', $this->task->thread))->assertRedirect();
    expect(tasksG6WarningRun('decline')->status)->toBe('done')->and($this->task->fresh()->early_warning['state'])->toBe('declined');
})->with(['started in Yak' => [false], 'asked in Slack' => [true]]);

it('offers the requester the other people with write access, and nobody else anything', function () {
    $writer = tasksG6Colleague($this->repository, 1, 'Wanda Writer');
    tasksG6Colleague($this->repository, 2, 'Rex Reader', 'read');
    $none = ['candidates' => [], 'isComplete' => true];

    expect(EarlyWarningData::candidatesForRead($this->task, $this->requester))->toBe(['candidates' => [['id' => $writer->id, 'name' => 'Wanda Writer']], 'isComplete' => true])
        ->and(EarlyWarningData::candidatesForRead($this->task, $writer))->toBe($none)
        ->and(EarlyWarningData::candidatesForRead($this->task, null))->toBe($none);

    $this->task->update(['early_warning' => [...$this->task->early_warning, 'state' => 'declined']]);

    expect(EarlyWarningData::candidates($this->task, $this->requester))->toBe([])
        ->and(EarlyWarningData::candidatesForRead($this->task, $this->requester))->toBe($none);
});

it('rewrites the Slack message after a pick in the dashboard', function () {
    $this->task->update(['source' => 'slack', 'early_warning' => [...$this->task->early_warning, 'slackChannel' => 'C1', 'slackTs' => '1.2']]);
    config()->set('yak.channels.slack.bot_token', 'xoxb-test');
    Http::fake(['slack.com/api/chat.update' => Http::response(['ok' => true])]);
    $writer = tasksG6Colleague($this->repository, 1, 'Wanda Writer');

    $this->actingAs($this->requester)->post(route('threads.co-owner.tag', $this->task->thread), ['user_id' => $writer->id])->assertSessionHasNoErrors();

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'chat.update') && $request['ts'] === '1.2'
        && ! str_contains(json_encode($request['blocks']), 'users_select'));
});

it('names the picked person when their access cannot be checked', function () {
    configureFakeGitHubApp();
    $writer = tasksG6Colleague($this->repository, 1, 'Wanda Writer', access: null);
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response([], 500)]);

    $this->actingAs($this->requester)->post(route('threads.co-owner.tag', $this->task->thread), ['user_id' => $writer->id])->assertRedirect();

    expect(tasksG6WarningRun('tag'))->status->toBe('failed')
        ->result->toBe(['reason' => 'access_check_failed'])
        ->message->toBe("Yak could not check Wanda Writer's access on GitHub. Try again in a minute.");
});
