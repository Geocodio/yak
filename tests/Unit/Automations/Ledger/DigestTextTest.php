<?php

use App\Models\AutomationEffect;
use App\Services\Automations\AutomationLedger;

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
