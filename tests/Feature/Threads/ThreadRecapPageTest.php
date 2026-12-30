<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\TurnSpeaker;
use App\Enums\MessageDelivery;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Http\Resources\ThreadRecapData;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/RecapHelpers.php';

beforeEach(fn () => $this->withoutVite());

it('gives a returning person the recap on the web and in the app, not in the phone API', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $priya, 'Hello');
    recapSeen($thread, $priya);
    recapComment($thread, $jonas, 'A remark while she was away');

    $this->actingAs($priya)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Show')
        ->where('recap.items.0.kind', 'comment')
        ->where('recap.items.0.text', 'commented: “A remark while she was away”')
        ->whereNot('recap.since', null)
        ->where('recap.hasEarlier', false));

    $this->getJson(route('app.threads.show', $thread), phoneHeadersFor($priya))->assertOk()->assertJsonMissingPath('recap');

    [$device] = phoneWithHeaders(['user_id' => $priya->id]);
    actingAsEmbed(embedSessionData($priya, $device));

    $this->get(route('app.embed.threads.show', $thread))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('recap.items.0.kind', 'comment')
        ->whereNot('recap.since', null));
});

it('gives a thread with one person a null recap', function () {
    [$thread, $priya] = recapWorld();
    recapSeen($thread, $priya);

    $this->actingAs($priya)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('recap', null));
});

it('lists a request that waited in the queue once, as what the run was asked, not also as a message', function () {
    [$thread, $priya, $jonas] = recapWorld();
    $first = startRecapTurn($thread, recapAsk($thread, $priya, 'Keep the Lost column'));
    YakTask::query()->whereKey($thread->headTask()->id)->update(['status' => TaskStatus::Success->value]);
    app(ThreadMessageSender::class)->send($thread->refresh(), $jonas, new ThreadMessageInput('Group the board by owner', null, null, (string) Str::uuid(), MessageDelivery::AfterTurn, null));
    finishRecapTurn($thread, $first, 'The Lost column stays.');
    app(QueuedMessageRunner::class)->afterTurn($first->refresh());
    $second = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    expect($second->id)->not->toBe($first->id);
    finishRecapTurn($thread, $second, 'Grouped by owner.');

    $items = collect(ThreadRecapData::for(recapFresh($thread), $priya, recapRuns($thread))['items']);

    expect($items->where('kind', 'message'))->toHaveCount(0)
        ->and($items->pluck('text')->filter(fn (string $text): bool => str_contains($text, 'Group the board by owner')))->toHaveCount(1);
});

it('lists a channel retry written after a run failed as a message, never as what the run was asked', function () {
    Queue::fake();
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    $task = $thread->refresh()->headTask();
    Repository::factory()->create(['slug' => $task->repo, 'is_active' => true]);
    $run = app(ThreadTurns::class)->start($task, 'Rename the button', null, 'sonnet', TaskRunKind::FollowUp, speaker: TurnSpeaker::outside('Sam Example', 'slack'));
    finishRecapTurn($thread, $run, 'Nothing came of it.', TurnState::Failed);
    $task->refresh()->forceFill(['status' => TaskStatus::Failed])->save();
    $this->travel(5)->seconds();

    app(StoppedTaskReplies::class)->handle($task->refresh(), "Try again and rename the link\nThanks", 'slack', 'Elena Costa');

    $items = collect(ThreadRecapData::for(recapFresh($thread), $priya, recapRuns($thread))['items']);
    $late = $items->firstWhere('kind', 'message');

    expect($items->firstWhere('person.name', 'Sam Example')['text'])->toBe('asked. The turn failed.')
        ->and($items->firstWhere('person.name', 'Sam Example')['person']['id'])->toBeNull()
        ->and($late['person']['name'])->toBe('Elena Costa')
        ->and($late['text'])->toBe('wrote: “Try again and rename the link”')
        ->and($items->where('kind', 'message'))->toHaveCount(1);
});
