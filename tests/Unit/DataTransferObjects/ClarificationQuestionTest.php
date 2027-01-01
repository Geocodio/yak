<?php

use App\DataTransferObjects\ClarificationQuestion;

it('builds a question from valid data', function () {
    $question = ClarificationQuestion::fromArray([
        'id' => 'payg_triggers',
        'header' => 'PAYG trigger',
        'question' => 'Fire only on rejection?',
        'options' => [
            ['label' => 'Only on rejection', 'description' => 'No card: free tier used up.'],
            ['label' => 'Also at 0', 'description' => 'Keep the issue trigger.'],
        ],
        'multi_select' => true,
    ]);

    expect($question)->not->toBeNull()
        ->and($question->id)->toBe('payg_triggers')
        ->and($question->multiSelect)->toBeTrue()
        ->and($question->toArray()['options'][1]['label'])->toBe('Also at 0');
});

it('rejects a question with fewer than two options', function () {
    expect(ClarificationQuestion::fromArray([
        'id' => 'one', 'header' => 'One', 'question' => 'Only one?',
        'options' => [['label' => 'Yes', 'description' => '']],
    ]))->toBeNull();
});

it('rejects a question without question text or id', function (array $data) {
    expect(ClarificationQuestion::fromArray($data))->toBeNull();
})->with([
    'no text' => [['id' => 'a', 'header' => 'A', 'question' => ' ', 'options' => [['label' => 'x'], ['label' => 'y']]]],
    'no id' => [['id' => '', 'header' => 'A', 'question' => 'Q?', 'options' => [['label' => 'x'], ['label' => 'y']]]],
]);

it('keeps at most four options, drops blank labels and defaults descriptions', function () {
    $question = ClarificationQuestion::fromArray([
        'id' => 'many', 'header' => 'Many', 'question' => 'Pick one',
        'options' => [['label' => 'a'], ['label' => ''], ['label' => 'b'], ['label' => 'c'], ['label' => 'd'], ['label' => 'e']],
    ]);

    expect(array_column($question->options, 'label'))->toBe(['a', 'b', 'c', 'd'])
        ->and($question->options[0]['description'])->toBe('')
        ->and($question->multiSelect)->toBeFalse();
});

it('falls back to the id as header', function () {
    $question = ClarificationQuestion::fromArray([
        'id' => 'demo_accounts', 'question' => 'Demo?', 'options' => [['label' => 'x'], ['label' => 'y']],
    ]);

    expect($question->header)->toBe('demo_accounts');
});

it('drops a question or option whose text field is not a scalar', function () {
    $options = [['label' => 'Small', 'description' => ['nested']], ['label' => 'Large'], ['label' => (object) []]];

    expect(ClarificationQuestion::fromArray(['id' => ['x'], 'question' => 'Which?', 'options' => $options]))->toBeNull()
        ->and(ClarificationQuestion::fromArray(['id' => 'scope', 'question' => 'Which?', 'header' => ['h'], 'options' => $options])?->toArray())
        ->toBe(['id' => 'scope', 'header' => 'scope', 'question' => 'Which?', 'options' => [['label' => 'Small', 'description' => '', 'preview' => ''], ['label' => 'Large', 'description' => '', 'preview' => '']], 'multi_select' => false]);
});

it('keeps an option preview and defaults it to empty', function () {
    $question = ClarificationQuestion::fromArray([
        'id' => 'q1', 'header' => 'Layout', 'question' => 'Which layout?',
        'options' => [
            ['label' => 'Inline', 'description' => 'Under the option', 'preview' => '![Inline mockup](inline.png)'],
            ['label' => 'Split', 'description' => 'Side panel'],
        ],
    ]);

    expect($question->options[0]['preview'])->toBe('![Inline mockup](inline.png)')
        ->and($question->options[1]['preview'])->toBe('')
        ->and($question->toArray()['options'][0]['preview'])->toBe('![Inline mockup](inline.png)');
});

it('does not take ordinary text and code for a drawing', function (string $preview) {
    $question = ClarificationQuestion::fromArray(['id' => 'q1', 'question' => 'Which?', 'options' => [['label' => 'A', 'preview' => $preview], ['label' => 'B']]]);

    expect($question->hasTextDrawing())->toBeFalse();
})->with([
    'markdown table' => ["| Plan | Price |\n|------|-------|\n| Pro | 10 |"],
    'diff' => ["```diff\n--- a/app.php\n+++ b/app.php\n+\$total = \$a + \$b;\n```"],
    'file tree' => ["```\napp\n├── Models\n└── Jobs\n```"],
    'shared file' => ['![Wide chat](wide-chat.html)'],
]);

it('finds a picture drawn with characters in the question, a description or a preview', function (string $question, string $description, string $preview) {
    $question = ClarificationQuestion::fromArray(['id' => 'q1', 'question' => $question, 'options' => [['label' => 'A', 'description' => $description, 'preview' => $preview], ['label' => 'B']]]);

    expect($question->hasTextDrawing())->toBeTrue();
})->with([
    'ascii box in the question' => ['+-----+', '', ''],
    'frame in a description' => ['Which?', '┌─┐', ''],
    'bar in a preview' => ['Which?', '', '████'],
]);
