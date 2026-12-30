<?php

use App\Enums\DecisionChoice;
use App\Enums\DecisionPick;
use App\Enums\DecisionState;
use App\Http\Resources\ThreadDecisionData;
use App\Models\Artifact;
use App\Models\ArtifactVersion;
use App\Models\TaskRun;
use App\Models\ThreadDecision;
use App\Models\User;
use App\Services\Threads\Decisions\DecisionText;
use App\Services\Threads\Decisions\ThreadDecisions;

require_once __DIR__ . '/../../../Support/DecisionFixtures.php';

/**
 * A decision about `board.html` with every column that a life can fill.
 *
 * @return array{0: stdClass, 1: ThreadDecision, 2: Artifact}
 */
function decisionFullRecord(): array
{
    $world = decisionFixture();
    $file = decisionFile($world, null, 'board.html');
    // One person for each part, and stored names that the account no longer has.
    foreach (['raiser' => 'Rita Raiser', 'second' => 'Elena Costa', 'decider' => 'Dan Decider', 'picker' => 'Paula Picker', 'withdrawer' => 'Walt Withdrawer'] as $part => $name) {
        $world->{$part} = User::factory()->create(['name' => $name]);
    }
    $decision = ThreadDecision::factory()->create([
        'thread_id' => $world->thread->id, 'raised_by_user_id' => $world->raiser->id, 'raised_by_name' => 'Old Name',
        'first_user_id' => $world->priya->id, 'first_name' => 'Old Name', 'first_text' => "Group by stage\nOldest first.", 'first_is_done' => false,
        'second_user_id' => $world->second->id, 'second_name' => 'Old Name', 'second_text' => "Group by owner\nmore", 'reason' => 'They clash.',
        'output_kind' => 'shared_file', 'artifact_id' => $file->id, 'artifact_version' => 2, 'state' => DecisionState::Settled,
        'choice' => DecisionChoice::Both, 'decided_by_user_id' => $world->decider->id, 'decided_at' => now()->subHour(),
        'preferences' => [(string) $world->sam->id => 'b', '999999' => 'a', (string) $world->jonas->id => 'a'],
        'pick' => DecisionPick::Mix, 'mix_text' => 'Both', 'picked_by_user_id' => $world->picker->id, 'picked_at' => now()->subMinutes(2),
        'withdrawn_by_user_id' => $world->withdrawer->id, 'withdrawn_at' => now()->subMinute(),
    ]);

    return [$world, $decision, $file];
}

it('shows the whole record of a decision', function () {
    [$world, $decision, $file] = decisionFullRecord();

    $data = ThreadDecisionData::for($world->thread, $decision->refresh());
    $names = fn (?array $person): ?array => $person === null ? null : [$person['id'], $person['firstName'], $person['colour'] === null];

    expect($names($data['raisedBy']))->toBe([$world->raiser->id, 'Rita', true])
        ->and($names($data['first']['person']))->toBe([$world->priya->id, 'Priya', false])
        ->and($names($data['second']['person']))->toBe([$world->second->id, 'Elena', true])
        ->and([$data['first']['text'], $data['first']['isDone'], $data['first']['version'], $data['second']['text']])->toBe(['Group by stage', false, 2, 'Group by owner'])
        ->and([$data['id'], $data['state'], $data['reason'], $data['outputKind'], $data['kind'], $data['titles']])->toBe([$decision->id, 'settled', 'They clash.', 'shared_file', 'conflict', null])
        ->and($data['file'])->toBe(['artifactId' => (string) $file->public_id, 'fileName' => 'board.html'])
        ->and($data['variants'])->toBe(['a' => 'board.variant-a.html', 'b' => 'board.variant-b.html'])
        ->and([$data['choice'], $data['decidedBy']['firstName'], $data['decidedAt']])->toBe(['both', 'Dan', now()->subHour()->toIso8601String()])
        ->and(array_map(fn (array $entry): array => [$entry['person']['firstName'], $entry['variant']], $data['preferences']))->toBe([['Sam', 'b'], ['Jonas', 'a']])
        ->and([$data['pick'], $data['mixText'], $data['pickedBy']['firstName'], $data['pickedAt']])->toBe(['mix', 'Both', 'Paula', now()->subMinutes(2)->toIso8601String()])
        ->and([$data['withdrawnBy']['firstName'], $data['withdrawnAt']])->toBe(['Walt', now()->subMinute()->toIso8601String()]);
});

it('leaves out what has not happened, and names the pages of a choice', function () {
    $world = decisionFixture();
    $open = ThreadDecision::factory()->create(['thread_id' => $world->thread->id])->refresh();
    $data = ThreadDecisionData::for($world->thread, $open);

    foreach (['raisedBy', 'file', 'variants', 'choice', 'decidedBy', 'decidedAt', 'pick', 'mixText', 'pickedBy', 'pickedAt', 'withdrawnBy', 'withdrawnAt', 'titles'] as $key) {
        expect($data[$key])->toBeNull($key);
    }

    $open->forceFill(['kind' => 'choice', 'choice_options' => ['question' => 'Which?', 'a' => ['title' => 'List', 'path' => 'list.html'], 'b' => ['title' => 'Cards', 'path' => 'cards.html']]])->save();
    $choice = ThreadDecisionData::for($world->thread, $open);

    expect($data['preferences'])->toBe([])
        ->and([$choice['kind'], $choice['titles'], $choice['variants']])->toBe(['choice', ['a' => 'List', 'b' => 'Cards'], ['a' => 'list.html', 'b' => 'cards.html']])
        ->and($open->titleOf(DecisionPick::B))->toBe('Cards');
});

it('freezes the card a request carries, with the person who did that step', function (string $role, string $decidedBy) {
    [$world, $decision] = decisionFullRecord();
    $expected = [
        'id' => $decision->id, 'role' => $role, 'choice' => 'both', 'pick' => null, 'decidedBy' => $decidedBy,
        'firstName' => 'Old Name', 'firstUserId' => $world->priya->id, 'firstText' => "Group by stage\nOldest first.", 'secondName' => 'Old Name', 'secondUserId' => $world->second->id,
        'fileName' => 'board.html', 'variantA' => 'board.variant-a.html', 'variantB' => 'board.variant-b.html',
    ];

    expect(DecisionText::card($decision->refresh(), $role))->toBe($expected);
})->with([
    ['request', 'Dan Decider'], ['both', 'Dan Decider'], ['pick', 'Paula Picker'], ['mix', 'Paula Picker'], ['withdrawn', 'Walt Withdrawer'],
]);

it('puts the pick, the titles of a choice and Someone on a card', function () {
    [, $decision] = decisionFullRecord();
    $decision->forceFill(['choice' => DecisionChoice::Second, 'decided_by_user_id' => null])->save();
    $card = DecisionText::card($decision, 'request');

    expect([$card['decidedBy'], $card['choice'], $card['fileName'], $card['variantA'], $card['variantB']])->toBe(['Someone', 'second', 'board.html', null, null])
        ->and(DecisionText::card($decision, 'pick', DecisionPick::B)['pick'])->toBe('b')
        ->and(DecisionText::card($decision, 'mix', DecisionPick::Mix)['pick'])->toBeNull();

    $decision->forceFill(['choice' => null, 'kind' => 'choice', 'choice_options' => ['question' => 'Which?', 'a' => ['title' => 'List', 'path' => 'list.html'], 'b' => ['title' => 'Cards', 'path' => 'cards.html']]])->save();
    $choice = DecisionText::card($decision, 'pick', DecisionPick::A);

    expect([$choice['choice'], $choice['pick'], $choice['kind'], $choice['fileName'], $choice['variantA'], $choice['variantB'], $choice['titles']])
        ->toBe(['both', 'a', 'choice', null, 'list.html', 'cards.html', ['a' => 'List', 'b' => 'Cards']]);
});

it('takes the shared page a turn wrote only when it wrote exactly one', function () {
    $world = decisionFixture();
    $run = decisionTurn($world, $world->priya, 'Make a board');
    $later = decisionTurn($world, $world->priya, 'Change it');
    $of = fn (TaskRun $turn): ?array => ($found = app(ThreadDecisions::class)->sharedFileOf($turn)) === null ? null : [$found['artifact']->filename, $found['version']];

    decisionFile($world, $run, 'notes.csv');
    $other = decisionFixture();
    decisionFile($other, $run, 'elsewhere.html');

    expect($of($run))->toBeNull();

    $board = decisionFile($world, $run, 'board.html');

    expect($of($run))->toBe(['board.html', 1])
        ->and($of($later))->toBeNull();

    foreach ([[2, $later], [3, $later]] as [$version, $turn]) {
        ArtifactVersion::query()->create(['artifact_id' => $board->id, 'version' => $version, 'task_run_id' => $turn->id, 'size_bytes' => 1, 'content_hash' => "v{$version}"]);
    }

    expect($of($later))->toBe(['board.html', 3])
        ->and($of($run))->toBe(['board.html', 1]);

    decisionFile($world, $run, 'second.html');

    expect($of($run))->toBeNull();
});
