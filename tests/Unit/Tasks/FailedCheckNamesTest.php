<?php

use App\Jobs\ProcessCIResultJob;

test('the failing check names come from the headings of the CI output, each once', function (string $output, array $names) {
    expect(ProcessCIResultJob::failedCheckNames($output))->toBe($names);
})->with([
    'headings with links' => ["## Tests (https://github.com/org/r/runs/1)\n\nlog\n\n## Lint (https://github.com/org/r/runs/2)\nlog", ['Tests', 'Lint']],
    'a name with brackets, and a heading without a link' => ["## Test (Browser) (http://ci.example/9)\n## Audit\n## Audit", ['Test (Browser)', 'Audit']],
    'plain output' => ['plain output', []],
]);
