<?php

use App\Support\LineDiff;

it('lists the lines a change removes and adds, with the lines around them', function () {
    $from = "{\n  \"permissions\": {\n    \"allow\": [\"Read\"]\n  }\n}\n";
    $to = "{\n  \"permissions\": {\n    \"allow\": [\"Read\", \"Bash(curl:*)\"]\n  },\n  \"env\": {}\n}\n";

    expect(LineDiff::changes($from, $to))->toBe([
        ['type' => 'context', 'text' => '{'],
        ['type' => 'context', 'text' => '  "permissions": {'],
        ['type' => 'remove', 'text' => '    "allow": ["Read"]'],
        ['type' => 'remove', 'text' => '  }'],
        ['type' => 'add', 'text' => '    "allow": ["Read", "Bash(curl:*)"]'],
        ['type' => 'add', 'text' => '  },'],
        ['type' => 'add', 'text' => '  "env": {}'],
        ['type' => 'context', 'text' => '}'],
    ]);
});

it('shows a new file as added lines and a removed file as removed lines', function () {
    expect(LineDiff::changes(null, "{\n}"))->toBe([['type' => 'add', 'text' => '{'], ['type' => 'add', 'text' => '}']])
        ->and(LineDiff::changes('{}', null))->toBe([['type' => 'remove', 'text' => '{}']])
        ->and(LineDiff::changes('{}', '{}'))->toBe([])
        ->and(LineDiff::changes("a\r\nb  \n", "a\nb"))->toBe([]);
});

it('falls back to removed then added lines for a change too long to compare', function () {
    $from = implode("\n", array_map(fn (int $line): string => "a{$line}", range(1, 600))) . "\nend";
    $to = implode("\n", array_map(fn (int $line): string => "b{$line}", range(1, 600))) . "\nend";

    $changes = LineDiff::changes($from, $to);

    expect($changes)->toHaveCount(1201)
        ->and($changes[0])->toBe(['type' => 'remove', 'text' => 'a1'])
        ->and($changes[600])->toBe(['type' => 'add', 'text' => 'b1'])
        ->and($changes[1200])->toBe(['type' => 'context', 'text' => 'end']);
});

it('keeps two lines around each change and marks what it leaves out', function () {
    $from = implode("\n", ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11']);
    $to = implode("\n", ['1', '2', '3', 'x', '5', '6', '7', '8', '9', '10', '11', '12']);

    expect(array_map(fn (array $line): string => $line['type'] . ':' . $line['text'], LineDiff::changes($from, $to)))->toBe([
        'context:2', 'context:3', 'remove:4', 'add:x', 'context:5', 'context:6', 'gap:', 'context:10', 'context:11', 'add:12',
    ]);
});
