<?php

use App\DataTransferObjects\DeepReviewCandidate;
use App\DataTransferObjects\DeepReviewResult;
use App\Exceptions\InvalidDeepReviewResult;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function deepCandidate(array $overrides = []): array
{
    return array_merge([
        'source' => 'specialist',
        'fast_finding' => null,
        'raised_by' => ['logic#1', 'security#1'],
        'file' => 'app/Billing/Refunds.php',
        'line' => 88,
        'severity' => 'must_fix',
        'category' => 'Correctness',
        'claim' => 'A second refund request pays out twice.',
        'failure_scenario' => 'Two requests arrive together and both pay.',
        'outcome' => 'reproduced',
        'evidence' => 'A test ends with two payout rows.',
        'proof_command' => 'php artisan test --filter=RefundTwiceTest',
        'proof_output' => 'FAILED',
        'proof_script' => ['path' => 'tests/Feature/RefundTwiceTest.php', 'content' => '<?php // test'],
        'suggestion' => null,
        'question' => null,
    ], $overrides);
}

/**
 * @param  list<array<string, mixed>>  $candidates
 */
function deepResultJson(array $candidates, int $version = 1): string
{
    return json_encode([
        'version' => $version,
        'summary' => 'Checked refunds.',
        'specialists' => [['name' => 'logic', 'run' => 1, 'candidates' => 2, 'note' => '']],
        'candidates' => $candidates,
    ], JSON_THROW_ON_ERROR);
}

it('parses a valid result', function () {
    $result = DeepReviewResult::fromJson(deepResultJson([deepCandidate(['extra' => 'ignored'])]));

    expect($result->summary)->toBe('Checked refunds.')
        ->and($result->specialists)->toBe([['name' => 'logic', 'run' => 1, 'candidates' => 2, 'note' => '']])
        ->and($result->candidates)->toHaveCount(1);

    $candidate = $result->candidates[0];
    expect($candidate)->toBeInstanceOf(DeepReviewCandidate::class)
        ->and($candidate->file)->toBe('app/Billing/Refunds.php')
        ->and($candidate->line)->toBe(88)
        ->and($candidate->proofScriptPath)->toBe('tests/Feature/RefundTwiceTest.php')
        ->and($candidate->proofScript)->toBe('<?php // test')
        ->and($candidate->suggestion)->toBeNull()
        ->and($candidate->isSerious())->toBeTrue()
        ->and($candidate->raisedCount())->toBe(2);
});

it('keeps a clean original and suggestion pair byte for byte', function () {
    $pair = "```original\nfoo(\$a);\n```\n\n```suggestion\nbar(\$a);\n```";

    expect(DeepReviewResult::fromJson(deepResultJson([deepCandidate(['suggestion' => "\n{$pair}\n"])]))->candidates[0]->suggestion)->toBe($pair)
        ->and(DeepReviewResult::fromJson(deepResultJson([deepCandidate(['suggestion' => "```original\nx\n```\n```suggestion\n```"])]))->candidates[0]->suggestion)->toBe("```original\nx\n```\n```suggestion\n```");
});

it('drops a suggestion that is not exactly one original and one suggestion block', function (string $suggestion) {
    $candidate = DeepReviewResult::fromJson(deepResultJson([deepCandidate(['suggestion' => $suggestion])]))->candidates[0];

    expect($candidate->suggestion)->toBeNull()->and($candidate->claim)->not->toBe('');
})->with([
    'the reported repro' => ["@org/team\n```js\n```suggestion\nx\n```\n<details open>"],
    'prose before' => ["Try this:\n```original\na\n```\n```suggestion\nb\n```"],
    'prose after' => ["```original\na\n```\n```suggestion\nb\n```\n<details open>"],
    'prose between' => ["```original\na\n```\nand then\n```suggestion\nb\n```"],
    'third fence' => ["```original\na\n```\n```suggestion\nb\n```\n```js\nc\n```"],
    'wrong order' => ["```suggestion\nb\n```\n```original\na\n```"],
    'fence inside content' => ["```original\na\n```x\n```\n```suggestion\nb\n```"],
    'longer fences' => ["````original\na\n````\n````suggestion\nb\n````"],
]);

it('keeps every candidate when one has an odd line, and reads a range as its first line', function (mixed $line, int $expected) {
    $result = DeepReviewResult::fromJson(deepResultJson([deepCandidate(), deepCandidate(['line' => $line, 'outcome' => 'traced'])]));

    expect($result->candidates)->toHaveCount(2)
        ->and($result->candidates[0]->line)->toBe(88)
        ->and($result->candidates[1]->line)->toBe($expected);
})->with(['null' => [null, 0], 'words' => ['whole file', 0], 'below zero' => [-1, 0], 'a range' => ['12-20', 12]]);

it('tolerates missing optional keys, a null proof script and a numeric string line', function () {
    $candidate = deepCandidate(['line' => '12', 'proof_script' => null]);
    unset($candidate['suggestion'], $candidate['proof_command'], $candidate['raised_by']);

    $parsed = DeepReviewResult::fromJson(deepResultJson([$candidate]))->candidates[0];

    expect($parsed->line)->toBe(12)
        ->and($parsed->proofScript)->toBeNull()
        ->and($parsed->proofScriptPath)->toBeNull()
        ->and($parsed->proofCommand)->toBeNull()
        ->and($parsed->raisedBy)->toBe([]);
});

it('rejects an invalid result, and says what is wrong', function (string $json, string $message) {
    expect(fn () => DeepReviewResult::fromJson($json))->toThrow(InvalidDeepReviewResult::class, $message);
})->with([
    'not JSON' => ['not json at all', 'not valid JSON'],
    'truncated JSON' => [fn () => substr(deepResultJson([deepCandidate()]), 0, 120), 'not valid JSON'],
    'not an object' => ['5', 'must be a JSON object'],
    'wrong version' => [fn () => deepResultJson([deepCandidate()], 2), 'version'],
    'no summary' => ['{"version":1,"candidates":[]}', '"summary"'],
    'no candidates' => ['{"version":1,"summary":"s"}', '"candidates"'],
    'a candidate that is no object' => ['{"version":1,"summary":"s","candidates":["x"]}', 'Candidate 0 must be an object'],
    'unknown source' => [fn () => deepResultJson([deepCandidate(['source' => 'x'])]), 'unknown source'],
    'unknown severity' => [fn () => deepResultJson([deepCandidate(['severity' => 'x'])]), 'unknown severity'],
    'unknown outcome' => [fn () => deepResultJson([deepCandidate(['outcome' => 'maybe'])]), 'unknown outcome'],
    'no file' => [fn () => deepResultJson([deepCandidate(['file' => ' '])]), 'file must be a non-empty string'],
    'no claim' => [fn () => deepResultJson([deepCandidate(['claim' => ''])]), 'claim must be a non-empty string'],
    'refuted without evidence' => [fn () => deepResultJson([deepCandidate(['outcome' => 'refuted', 'evidence' => ' '])]), 'needs evidence'],
    'unproven without a question' => [fn () => deepResultJson([deepCandidate(['outcome' => 'unproven', 'question' => null])]), 'needs a question'],
    'fast without fast_finding' => [fn () => deepResultJson([deepCandidate(['source' => 'fast', 'fast_finding' => null])]), 'fast_finding'],
    'over 2 MB' => [fn () => str_repeat(' ', 2 * 1024 * 1024 + 1), 'too large'],
]);

it('rejects an unsafe file path', function (string $file) {
    DeepReviewResult::fromJson(deepResultJson([deepCandidate(), deepCandidate(['file' => $file])]));
})->with([
    'newline' => ["app/a.php\nb"],
    'backtick' => ['app/`id`.php'],
    'control character' => ["app/a\x07.php"],
    'absolute' => ['/etc/passwd'],
    'parent segment' => ['app/../../x.php'],
    'backslash parent segment' => ['app\\..\\x.php'],
])->throws(InvalidDeepReviewResult::class, 'Candidate 1: file must be a plain relative path');

it('cuts long proof output and scripts', function () {
    $parsed = DeepReviewResult::fromJson(deepResultJson([deepCandidate([
        'proof_output' => str_repeat('é', 5000),
        'proof_script' => ['path' => 'a.php', 'content' => str_repeat('x', 25000)],
    ])]))->candidates[0];

    expect(mb_strlen((string) $parsed->proofOutput))->toBe(4000)
        ->and(mb_strlen((string) $parsed->proofScript))->toBe(20000);
});

it('keeps a known category and maps any other to Correctness', function (string $category, string $expected) {
    expect(DeepReviewResult::fromJson(deepResultJson([deepCandidate(['category' => $category])]))->candidates[0]->category)->toBe($expected);
})->with([
    ...array_map(fn (string $category): array => [$category, $category], ['Correctness', 'Security', 'Data', 'Compatibility', 'Tests', 'Performance', 'Conventions', 'Ticket Alignment']),
    'unknown' => ['Deployment', 'Correctness'],
]);

it('downgrades a reproduced candidate that has no command or no output to traced', function (array $overrides) {
    $parsed = DeepReviewResult::fromJson(deepResultJson([deepCandidate(['outcome' => 'reproduced', 'evidence' => 'The path was traced.', ...$overrides])]))->candidates[0];

    expect($parsed->outcome)->toBe('traced');
})->with([
    'no command' => [['proof_command' => null]],
    'blank command' => [['proof_command' => '  ']],
    'no output' => [['proof_output' => null]],
    'blank output' => [['proof_output' => '']],
]);

it('keeps a reproduced candidate that has both a command and its output', function () {
    expect(DeepReviewResult::fromJson(deepResultJson([deepCandidate(['outcome' => 'reproduced'])]))->candidates[0]->outcome)->toBe('reproduced');
});

it('downgrades a traced candidate without evidence to unproven with a question', function () {
    $parsed = DeepReviewResult::fromJson(deepResultJson([deepCandidate(['outcome' => 'traced', 'evidence' => '', 'question' => null])]))->candidates[0];

    expect($parsed->outcome)->toBe('unproven')
        ->and($parsed->question)->toBe('Is this a real problem? A second refund request pays out twice.');
});

it('keeps the model question when a traced candidate without evidence is downgraded', function () {
    $parsed = DeepReviewResult::fromJson(deepResultJson([deepCandidate(['outcome' => 'traced', 'evidence' => null, 'question' => 'Is retry on?'])]))->candidates[0];

    expect($parsed->outcome)->toBe('unproven')->and($parsed->question)->toBe('Is retry on?');
});

it('keeps the question of an unproven candidate that also has a trace as evidence', function () {
    $result = DeepReviewResult::fromJson(deepResultJson([deepCandidate([
        'outcome' => 'unproven',
        'evidence' => 'refund() at app/Billing/Refunds.php:88 reads the balance before the lock.',
        'proof_command' => null,
        'proof_output' => null,
        'question' => 'Do two refund requests for one charge ever arrive together? If yes, the customer is paid twice.',
    ])]));

    expect($result->candidates[0]->outcome)->toBe('unproven')
        ->and($result->candidates[0]->evidence)->toContain('Refunds.php:88')
        ->and($result->questions())->toHaveCount(1)
        ->and($result->questions()[0]->question)->toStartWith('Do two refund requests');
});

it('downgrades a reproduced candidate with neither a command nor evidence all the way to unproven', function () {
    $parsed = DeepReviewResult::fromJson(deepResultJson([deepCandidate(['outcome' => 'reproduced', 'proof_command' => null, 'evidence' => null])]))->candidates[0];

    expect($parsed->outcome)->toBe('unproven')->and($parsed->question)->toStartWith('Is this a real problem? ');
});

it('drops a suggestion with an indented or tilde fence line inside a block', function (string $suggestion) {
    expect(DeepReviewResult::fromJson(deepResultJson([deepCandidate(['suggestion' => $suggestion])]))->candidates[0]->suggestion)->toBeNull();
})->with([
    'the reported repro' => ["```original\nfoo\n```\n```suggestion\nbar\n  ```\n@everyone <b>x\n```"],
    'one space' => ["```original\nfoo\n```\n```suggestion\nbar\n ```\nx\n```"],
    'three spaces' => ["```original\nfoo\n```\n```suggestion\nbar\n   ```\nx\n```"],
    'indented in the original block' => ["```original\nfoo\n  ```\n```\n```suggestion\nbar\n```"],
    'a tilde line' => ["```original\nfoo\n```\n```suggestion\nbar\n~~~\nx\n```"],
    'an indented tilde line' => ["```original\nfoo\n```\n```suggestion\nbar\n  ~~~~\nx\n```"],
]);

it('keeps a pair whose content has four spaces of indentation byte for byte', function () {
    $pair = "```original\nif (\$a) {\n    foo();\n}\n```\n```suggestion\nif (\$a) {\n    bar();\n}\n```";

    expect(DeepReviewResult::fromJson(deepResultJson([deepCandidate(['suggestion' => $pair])]))->candidates[0]->suggestion)->toBe($pair);
});

it('splits the candidates into findings, questions, fast outcomes and counts', function () {
    $result = DeepReviewResult::fromJson(deepResultJson([
        deepCandidate(['outcome' => 'reproduced']),
        deepCandidate(['outcome' => 'traced']),
        deepCandidate(['outcome' => 'unproven', 'question' => 'Is retry enabled?']),
        deepCandidate(['outcome' => 'refuted']),
        deepCandidate(['source' => 'fast', 'fast_finding' => 2, 'outcome' => 'traced', 'severity' => 'consider']),
    ]));

    expect($result->findings())->toHaveCount(2)
        ->and($result->questions())->toHaveCount(1)
        ->and($result->questions()[0]->question)->toBe('Is retry enabled?')
        ->and($result->fastOutcomes())->toHaveCount(1)
        ->and($result->fastOutcomes()[0]->fastFinding)->toBe(2)
        ->and($result->fastOutcomes()[0]->isSerious())->toBeFalse()
        ->and(DeepReviewResult::fromJson(deepResultJson([deepCandidate(['severity' => 'should_fix'])]))->candidates[0]->isSerious())->toBeTrue()
        ->and($result->counts())->toBe(['reproduced' => 1, 'traced' => 2, 'refuted' => 1, 'unproven' => 1]);
});

it('reads the result from the reply of the agent', function (string $reply) {
    $candidate = deepCandidate(['proof_output' => "output:\n```\nFAILED\n```\nend"]);
    $result = DeepReviewResult::fromAgentReply(str_replace('RESULT', deepResultJson([$candidate]), $reply));

    expect($result->candidates)->toHaveCount(1)
        ->and($result->candidates[0]->proofOutput)->toBe("output:\n```\nFAILED\n```\nend");
})->with([
    'bare JSON' => ['RESULT'],
    'bare JSON with prose that has no brace' => ['Done. RESULT That is all.'],
    'a fence with prose around it' => ["Done.\n\n```json\nRESULT\n```\n\nThat is all {really}."],
    'progress markers before it' => ["[[yak:proved 1 traced]]\n[[yak:candidates 1]]\n```json\nRESULT\n```"],
    'an example fence before it' => ["```json\n{\"example\": true}\n```\n```json\nRESULT\n```"],
]);

it('rejects an empty reply', function () {
    DeepReviewResult::fromAgentReply('   ');
})->throws(InvalidDeepReviewResult::class, 'The deep check reply did not contain a result.');

it('rejects a truncated reply', function () {
    DeepReviewResult::fromAgentReply("```json\n" . substr(deepResultJson([deepCandidate()]), 0, 120));
})->throws(InvalidDeepReviewResult::class, 'not valid JSON');
