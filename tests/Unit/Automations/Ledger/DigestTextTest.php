<?php

use App\Models\AutomationEffect;
use App\Services\Automations\AutomationDigest;
use App\Services\Automations\AutomationLedger;

/**
 * @return array{needsYou: list<array{automation: string, text: string, url: string}>, happened: list<array{automation: string, text: string, url: string}>, quiet: array<string, int>, dropped: array<string, int>}
 */
function ledgerAreaDigest(int $needs = 0, int $happened = 0, array $quiet = [], array $dropped = []): array
{
    $item = ['automation' => 'Weekly look', 'text' => 'Text.', 'url' => 'https://example.test/open'];

    return ['needsYou' => array_fill(0, $needs, $item), 'happened' => array_fill(0, $happened, $item), 'quiet' => $quiet, 'dropped' => $dropped];
}

function ledgerAreaDigestService(): AutomationDigest
{
    return (new ReflectionClass(AutomationDigest::class))->newInstanceWithoutConstructor();
}

it('counts what needs the person and what happened in one sentence', function (int $needs, int $happened, string $sentence): void {
    expect(ledgerAreaDigestService()->summary(ledgerAreaDigest($needs, $happened)))->toBe($sentence);
})->with([
    'nothing' => [0, 0, 'Your automations: nothing needs you, 0 happened.'],
    'one thing' => [1, 2, 'Your automations: 1 thing needs you, 2 happened.'],
    'two things' => [2, 0, 'Your automations: 2 things need you, 0 happened.'],
]);

it('writes a section for each kind of news and none for an empty one', function (): void {
    $text = ledgerAreaDigestService()->markdown(ledgerAreaDigest(1, 1, ['One' => 1, 'Three' => 3], ['One' => 1, 'Two' => 2]));

    expect($text)->toBe(implode("\n", [
        'Your automations: 1 thing needs you, 1 happened.',
        '', '## Needs you', '- [Weekly look](https://example.test/open): Text.',
        '', '## What happened', '- [Weekly look](https://example.test/open): Text.',
        '', '## Quiet runs', '- One: 1 run with nothing to report', '- Three: 3 runs with nothing to report',
        '', '## Dropped events', '- One: 1 event was dropped', '- Two: 2 events were dropped',
    ]))->and(ledgerAreaDigestService()->markdown(ledgerAreaDigest()))->toBe('Your automations: nothing needs you, 0 happened.');
});

it('is empty only when every section is empty', function (array $digest, bool $isEmpty): void {
    expect(ledgerAreaDigestService()->isEmpty($digest))->toBe($isEmpty);
})->with([
    'nothing' => [ledgerAreaDigest(), true],
    'needs you' => [ledgerAreaDigest(needs: 1), false],
    'happened' => [ledgerAreaDigest(happened: 1), false],
    'quiet' => [ledgerAreaDigest(quiet: ['One' => 1]), false],
    'dropped' => [ledgerAreaDigest(dropped: ['One' => 1]), false],
]);

it('reads the repository of a pull request or issue that an effect touched', function (string $reference, ?string $name): void {
    $effect = new AutomationEffect;
    $effect->setRawAttributes(['subject_ref' => $reference]);

    expect(AutomationLedger::repositoryNameOf($effect))->toBe($name);
})->with([
    'short form' => ['acme/widgets#7', 'acme/widgets'],
    'pull request address' => ['https://github.com/acme/widgets/pull/7', 'acme/widgets'],
    'issue address' => ['https://github.com/acme/widgets/issues/7', 'acme/widgets'],
    'a thread id' => ['abc123', null],
]);
