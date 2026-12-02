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

it('rejects a file that is not JSON', function () {
    DeepReviewResult::fromJson('not json at all');
})->throws(InvalidDeepReviewResult::class, 'not valid JSON');

it('rejects truncated JSON', function () {
    DeepReviewResult::fromJson(substr(deepResultJson([deepCandidate()]), 0, 120));
})->throws(InvalidDeepReviewResult::class, 'not valid JSON');

it('rejects a wrong version', function () {
    DeepReviewResult::fromJson(deepResultJson([deepCandidate()], 2));
})->throws(InvalidDeepReviewResult::class, 'version');

it('rejects a refuted candidate without evidence', function () {
    DeepReviewResult::fromJson(deepResultJson([deepCandidate(['outcome' => 'refuted', 'evidence' => ' '])]));
})->throws(InvalidDeepReviewResult::class, 'evidence');

it('rejects an unproven candidate without a question', function () {
    DeepReviewResult::fromJson(deepResultJson([deepCandidate(['outcome' => 'unproven', 'question' => null])]));
})->throws(InvalidDeepReviewResult::class, 'question');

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

it('rejects a fast candidate without fast_finding', function () {
    DeepReviewResult::fromJson(deepResultJson([deepCandidate(['source' => 'fast', 'fast_finding' => null])]));
})->throws(InvalidDeepReviewResult::class, 'fast_finding');

it('rejects an unknown outcome', function () {
    DeepReviewResult::fromJson(deepResultJson([deepCandidate(['outcome' => 'maybe'])]));
})->throws(InvalidDeepReviewResult::class, 'outcome');

it('rejects an oversized file', function () {
    DeepReviewResult::fromJson(str_repeat(' ', 2 * 1024 * 1024 + 1));
})->throws(InvalidDeepReviewResult::class, 'too large');

it('cuts long proof output and scripts', function () {
    $parsed = DeepReviewResult::fromJson(deepResultJson([deepCandidate([
        'proof_output' => str_repeat('é', 5000),
        'proof_script' => ['path' => 'a.php', 'content' => str_repeat('x', 25000)],
    ])]))->candidates[0];

    expect(mb_strlen((string) $parsed->proofOutput))->toBe(4000)
        ->and(mb_strlen((string) $parsed->proofScript))->toBe(20000);
});

it('keeps Ticket Alignment as a category', function () {
    $parsed = DeepReviewResult::fromJson(deepResultJson([deepCandidate(['category' => 'Ticket Alignment'])]))->candidates[0];

    expect($parsed->category)->toBe('Ticket Alignment');
});

it('maps an unknown category to Correctness', function () {
    $parsed = DeepReviewResult::fromJson(deepResultJson([deepCandidate(['category' => 'Deployment'])]))->candidates[0];

    expect($parsed->category)->toBe('Correctness');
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
        ->and($result->counts())->toBe(['reproduced' => 1, 'traced' => 2, 'refuted' => 1, 'unproven' => 1]);
});

it('reads a bare JSON reply', function () {
    expect(DeepReviewResult::fromAgentReply(deepResultJson([deepCandidate()]))->candidates)->toHaveCount(1);
});

it('reads a fenced reply with prose around it', function () {
    $reply = "Done.\n\n```json\n" . deepResultJson([deepCandidate()]) . "\n```\n\nThat is all.";

    expect(DeepReviewResult::fromAgentReply($reply)->candidates)->toHaveCount(1);
});

it('reads a reply whose JSON strings contain triple backticks', function () {
    $candidate = deepCandidate(['proof_output' => "output:\n```\nFAILED\n```\nend"]);
    $reply = "```json\n" . deepResultJson([$candidate]) . "\n```";

    expect(DeepReviewResult::fromAgentReply($reply)->candidates[0]->proofOutput)->toBe("output:\n```\nFAILED\n```\nend");
});

it('rejects an empty reply', function () {
    DeepReviewResult::fromAgentReply('   ');
})->throws(InvalidDeepReviewResult::class, 'The deep review reply did not contain a result.');

it('rejects a truncated reply', function () {
    $json = deepResultJson([deepCandidate()]);

    DeepReviewResult::fromAgentReply("```json\n" . substr($json, 0, 120));
})->throws(InvalidDeepReviewResult::class);
