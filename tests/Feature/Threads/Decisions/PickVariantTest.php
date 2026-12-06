<?php

use App\Enums\QueuePauseReason;
use App\Http\Resources\ThreadSharedFilesData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadParticipant;
use App\Models\User;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPushNotification;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakePushEndpoint;

require_once __DIR__ . '/../../../Support/DecisionHelpers.php';

/**
 * The team chose Build both and the build turn wrote both variant files.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: User, 4: ThreadDecision, 5: TaskRun}
 */
function decisionWithVariants(bool $bothFiles = true): array
{
    [$thread, $priya, $jonas, $sam, $decision, $raising] = openSharedFileDecision();
    chooseDecision($thread, $sam, $decision, 'both')->assertOk();
    $build = runsAfter($thread, $raising)[0];
    collectVariants($thread, $build, $bothFiles ? ['board.variant-a.html', 'board.variant-b.html'] : ['board.variant-a.html']);
    finishRecapTurn($thread, $build, 'Built both.');

    return [$thread->refresh(), $priya, $jonas, $sam, $decision->refresh(), $build->refresh()];
}

it('names a preference and never counts it', function () {
    [$thread, $priya, , , $decision] = decisionWithVariants();
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    preferVariant($thread, $priya, $decision, 'b')->assertOk();
    $response = preferVariant($thread, $elena, $decision, 'a')->assertOk();

    expect(array_map(fn (array $entry): array => [$entry['person']['name'], $entry['variant']], $response->json('decision.preferences')))->toBe([['Priya Nair', 'b'], ['Elena Costa', 'a']]);

    $response = preferVariant($thread, $priya, $decision, 'a')->assertOk();

    expect(array_map(fn (array $entry): array => [$entry['person']['name'], $entry['variant']], $response->json('decision.preferences')))->toBe([['Priya Nair', 'a'], ['Elena Costa', 'a']]);

    $response = preferVariant($thread, $priya, $decision, null)->assertOk();

    expect(array_column($response->json('decision.preferences'), 'variant'))->toBe(['a'])
        ->and(ThreadParticipant::query()->where('thread_id', $thread->id)->where('user_id', $elena->id)->exists())->toBeTrue()
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'decision')->latest('sequence')->first()->payload['preferences'])->toHaveCount(1);
});

it('settles with Pick B and asks Claude once', function () {
    [$thread, , , $sam, $decision, $build] = decisionWithVariants();

    $response = pickVariant($thread, $sam, $decision, 'b')->assertOk();
    $started = runsAfter($thread, $build);

    expect($response->json('decision.state'))->toBe('settled')
        ->and($response->json('decision.pick'))->toBe('b')
        ->and($response->json('decision.pickedBy.name'))->toBe('Sam Example')
        ->and($started)->toHaveCount(1)
        ->and($started[0]->prompt)->toContain('The team picked variant B. Copy board.variant-b.html over board.html exactly as it is.')
        ->and($started[0]->prompt)->toContain('Use variant B for board.html')
        ->and($thread->refresh()->queue_paused_reason)->toBeNull();
});

it("carries the typed text of Mix the two as Sam's request", function () {
    [$thread, , , $sam, $decision, $build] = decisionWithVariants();

    $response = pickVariant($thread, $sam, $decision, 'mix', 'B, plus the next-step order from A')->assertOk();
    $prompt = runsAfter($thread, $build)[0]->prompt;

    expect($response->json('decision.pick'))->toBe('mix')
        ->and($response->json('decision.mixText'))->toBe('B, plus the next-step order from A')
        ->and($prompt)->toContain('The team asked for a mix of board.variant-a.html and board.variant-b.html. Write the result to board.html')
        ->and($prompt)->toContain("[Yak: request from Sam Example]\n\nB, plus the next-step order from A")
        ->and(strpos($prompt, 'The team asked for a mix'))->toBeLessThan(strpos($prompt, '[Yak: request from Sam Example]'));

    pickVariant($thread, $sam, ThreadDecision::query()->sole(), 'mix', 'Again')->assertStatus(409);
});

it('needs the text of a mix', function () {
    [$thread, , , $sam, $decision] = decisionWithVariants();

    pickVariant($thread, $sam, $decision, 'mix')->assertStatus(422)->assertJsonValidationErrors('text');

    expect($decision->refresh()->state->value)->toBe('variants');
});

it('shows the new version as asked by both requesters and the picker', function () {
    [$thread, $priya, $jonas, $sam, $decision, $build] = decisionWithVariants();
    pickVariant($thread, $sam, $decision, 'a')->assertOk();
    $pickRun = runsAfter($thread, $build)[0];

    collectSharedHtml($thread, str_replace('Meridian', 'Meridian Pick', (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'))), 'board.html', $pickRun);
    finishRecapTurn($thread, $pickRun, 'Copied variant A.');
    $board = collect(ThreadSharedFilesData::for(recapFresh($thread)))->firstWhere('name', 'board.html');

    expect(array_column($board['askedBy'], 'id'))->toEqualCanonicalizing([$sam->id, $priya->id, $jonas->id])
        ->and(array_column($board['versions'], 'version'))->toBe([2]);
});

it('cannot pick a missing variant but a mix still settles', function () {
    [$thread, , , $sam, $decision, $build] = decisionWithVariants(bothFiles: false);

    pickVariant($thread, $sam, $decision, 'b')->assertStatus(409)->assertJson(['error' => 'variant_missing', 'message' => 'That variant is not ready yet.']);

    expect($decision->refresh()->state->value)->toBe('variants')
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision);

    pickVariant($thread, $sam, $decision, 'mix', 'Use A and add the footer')->assertOk()->assertJsonPath('decision.state', 'settled');

    expect($thread->refresh()->queue_paused_reason)->toBeNull()
        ->and(runsAfter($thread, $build))->toHaveCount(1);
});

it('refuses a preference or a pick before the build and after the pick', function () {
    [$thread, , , $sam, $decision, $raising] = openSharedFileDecision();

    preferVariant($thread, $sam, $decision, 'a')->assertStatus(409)->assertJson(['error' => 'decision_answered']);
    pickVariant($thread, $sam, $decision, 'a')->assertStatus(409)->assertJson(['error' => 'decision_answered']);

    chooseDecision($thread, $sam, $decision, 'both')->assertOk();
    $build = runsAfter($thread, $raising)[0];
    collectVariants($thread, $build);
    finishRecapTurn($thread, $build, 'Built both.');
    pickVariant($thread, $sam, $decision, 'a')->assertOk();

    preferVariant($thread, $sam, $decision, 'b')->assertStatus(409)->assertJson(['error' => 'decision_answered', 'message' => 'Someone answered this decision already.']);
    pickVariant($thread, $sam, $decision, 'b')->assertStatus(409)->assertJson(['error' => 'decision_answered']);

    expect(runsAfter($thread, $build))->toHaveCount(1);
});

it('tells both requesters the pick and not the picker', function () {
    Notification::fake();
    test()->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnFalse()->byDefault();
    $push = FakePushEndpoint::install();
    [$thread, $priya, $jonas, $sam, $decision] = decisionWithVariants();

    foreach ([$priya, $jonas, $sam] as $person) {
        $push->subscription($person);
    }

    Notification::fake();
    pickVariant($thread, $sam, $decision, 'b')->assertOk();

    foreach ([$priya, $jonas] as $person) {
        $sent = Notification::sent($person, ThreadPushNotification::class)->filter(fn (ThreadPushNotification $notification): bool => $notification->payload['event'] === 'decision');
        expect($sent)->toHaveCount(1)->and($sent->first()->payload['body'])->toBe('Sam picked variant B');
    }

    expect(Notification::sent($sam, ThreadPushNotification::class)->filter(fn (ThreadPushNotification $notification): bool => $notification->payload['event'] === 'decision'))->toHaveCount(0);
});
