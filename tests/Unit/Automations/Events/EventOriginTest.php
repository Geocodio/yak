<?php

use App\Models\AutomationRun;
use App\Services\Automations\AutomationEventDrain;
use App\Services\Automations\Events\EventOrigin;

it('builds the chain from the run that caused the work', function (): void {
    $run = (new AutomationRun)->forceFill(['automation_id' => 8, 'trigger_depth' => 1, 'origin_chain' => [5]]);

    expect((new EventOrigin)->forRun($run))->toBe([8, 1, [5, 8]])
        ->and((new EventOrigin)->forRun((new AutomationRun)->forceFill(['automation_id' => 8, 'trigger_depth' => 0])))->toBe([8, 0, [8]]);
});

it('finds no origin for the work of a person', function (): void {
    $origin = new EventOrigin;

    expect($origin->forRun(null))->toBe([null, 0, []])
        ->and($origin->forThread(null))->toBe([null, 0, []])
        ->and($origin->forPullRequest(null))->toBe([null, 0, []])
        ->and($origin->forPullRequest(''))->toBe([null, 0, []])
        ->and($origin->forPullRequestNumber('acme/app', null))->toBe([null, 0, []]);
});

it('counts the events a payload carries', function (?string $payload, int $count): void {
    expect(AutomationEventDrain::eventCount($payload))->toBe($count);
})->with([
    'two events' => ["```json\n{\"events\": [{}, {}]}\n```", 2],
    'nothing' => [null, 0],
    'not json' => ["```json\nnope\n```", 0],
    'other json' => ["```json\n{\"a\": 1}\n```", 0],
]);
