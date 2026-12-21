<?php

use App\Support\LineDiff;

it('lists the lines a change removes and adds, without the lines both share', function () {
    $from = "{\n  \"permissions\": {\n    \"allow\": [\"Read\"]\n  }\n}\n";
    $to = "{\n  \"permissions\": {\n    \"allow\": [\"Read\", \"Bash(curl:*)\"]\n  },\n  \"env\": {}\n}\n";

    expect(LineDiff::changes($from, $to))->toBe([
        ['type' => 'remove', 'text' => '    "allow": ["Read"]'],
        ['type' => 'remove', 'text' => '  }'],
        ['type' => 'add', 'text' => '    "allow": ["Read", "Bash(curl:*)"]'],
        ['type' => 'add', 'text' => '  },'],
        ['type' => 'add', 'text' => '  "env": {}'],
    ]);
});

it('shows a new file as added lines and a removed file as removed lines', function () {
    expect(LineDiff::changes(null, "{\n}"))->toBe([['type' => 'add', 'text' => '{'], ['type' => 'add', 'text' => '}']])
        ->and(LineDiff::changes('{}', null))->toBe([['type' => 'remove', 'text' => '{}']])
        ->and(LineDiff::changes('{}', '{}'))->toBe([]);
});

it('falls back to removed then added lines for a change too long to compare', function () {
    $from = implode("\n", array_map(fn (int $line): string => "a{$line}", range(1, 600)));
    $to = implode("\n", array_map(fn (int $line): string => "b{$line}", range(1, 600)));

    $changes = LineDiff::changes($from, $to);

    expect($changes)->toHaveCount(1200)
        ->and($changes[0])->toBe(['type' => 'remove', 'text' => 'a1'])
        ->and($changes[600])->toBe(['type' => 'add', 'text' => 'b1']);
});
