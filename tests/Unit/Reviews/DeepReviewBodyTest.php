<?php

use App\DataTransferObjects\DeepReviewCandidate;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\DeepReviewResult;
use App\Services\DeepReview\DeepReviewBody;

function reviewsG2Candidate(array $with = []): DeepReviewCandidate
{
    return DeepReviewCandidate::fromArray($with + ['source' => 'specialist', 'raised_by' => ['logic#1', 'logic#2', 'security#1'], 'file' => 'a.php', 'line' => 3, 'severity' => 'consider', 'category' => 'Tests', 'claim' => 'nit: Rename it.', 'outcome' => 'traced', 'evidence' => 'Seen in code.'], 0);
}

function reviewsG2BodyPlan(): DeepReviewPlan
{
    return new DeepReviewPlan(true, [['code' => 'x', 'text' => 'the change is large']], false, [['name' => 'logic', 'model' => 'f', 'runs' => 3, 'file_orders' => []], ['name' => 'security', 'model' => 'o', 'runs' => 1, 'file_orders' => []]], [], 'Money.');
}

function reviewsG2BodyResult(): DeepReviewResult
{
    return new DeepReviewResult('Sum.', [['name' => 'logic', 'run' => 1, 'candidates' => 1, 'note' => ''], ['name' => 'logic', 'run' => 2, 'candidates' => 1, 'note' => ''], ['name' => 'tests', 'run' => 1, 'candidates' => 0, 'note' => '']], [
        reviewsG2Candidate(),
        reviewsG2Candidate(['outcome' => 'unproven', 'question' => 'Why?']),
        reviewsG2Candidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'refuted']),
        reviewsG2Candidate(['source' => 'fast', 'fast_finding' => 2, 'outcome' => 'reproduced', 'proof_command' => 'run', 'proof_output' => 'out']),
    ]);
}

const REVIEWS_G2_PAIR = "```original\na\n```\n```suggestion\nb\n```";

it('words a comment in both styles, with the suggestion, the proof and who found it', function () {
    $candidate = reviewsG2Candidate(['suggestion' => REVIEWS_G2_PAIR]);
    $question = reviewsG2Candidate(['outcome' => 'unproven', 'question' => 'Why?', 'proof_command' => 'run', 'proof_output' => 'out']);

    expect(DeepReviewBody::label($candidate))->toBe('Tests · NITPICK · traced')
        ->and(DeepReviewBody::comment($candidate, reviewsG2BodyPlan()))->toBe("nit: Rename it.\n\n" . REVIEWS_G2_PAIR . "\n\n<details><summary>Proof</summary>\n\nSeen in code.\n\nFound by: logic (2 of 3 runs), security.\n</details>")
        ->and(DeepReviewBody::comment($candidate, reviewsG2BodyPlan(), style: 'plain'))->toBe("**Nit.** Rename it.\n\n" . REVIEWS_G2_PAIR . "\n\n<details><summary>Traced through the code</summary>\n\nSeen in code.\n\n</details>\n\n<sub>Tests · found by logic (2 of 3 runs) and security</sub>")
        ->and(DeepReviewBody::comment($question, reviewsG2BodyPlan(), style: 'plain'))->toBe("**Question.** Why?\n\n<details><summary>What Yak checked</summary>\n\nSeen in code.\n\n```\nrun\n```\n\n```\nout\n```\n\n</details>\n\n<sub>Tests · found by logic (2 of 3 runs) and security · the code alone does not answer this</sub>");
});

it('writes every part of a review body in the labels style', function () {
    $body = DeepReviewBody::review(reviewsG2BodyPlan(), reviewsG2BodyResult(), [], [reviewsG2Candidate()], 2, [reviewsG2Candidate(['source' => 'fast', 'fast_finding' => 3])], 'NOTE', 'abc1234', 'FOOT', true);

    expect($body)->toBe("**Deep check.** It ran because the change is large.\n\nThe first check requested changes for a finding that this check withdrew. A person should confirm and dismiss that request.\n\nNew commits arrived while this check ran, so Yak posted it as a comment on `abc1234`. Comment `/yak check` for the latest changes.\n\nSpecialists: logic (2 runs), tests.\n\nChecked 4 candidates: 1 reproduced, 1 traced, 1 refuted, 1 unproven. 1 findings, 0 as line comments.\n\n#### Findings\n\n**[Tests · NITPICK · traced]** `a.php:3`\n\nnit: Rename it.\n\n<details><summary>Proof</summary>\n\nSeen in code.\n\nFound by: logic (2 of 3 runs), security.\n</details>\n\n#### Questions\n\n- `a.php:3`: Why?\n\n#### Earlier findings\n\n- `a.php:3` nit: Rename it. The deep check confirmed this by tracing.\n\n2 more findings were left out to keep this comment short. They are stored with the check.\n\n<details>\n<summary>For the reviewer</summary>\n\nSum.\n</details>\n\nNOTE\n\nFOOT");
});

it('writes every part of a review body in the plain style', function () {
    $body = DeepReviewBody::review(reviewsG2BodyPlan(), reviewsG2BodyResult(), [], [reviewsG2Candidate()], 1, [reviewsG2Candidate(['source' => 'fast', 'fast_finding' => 3, 'outcome' => 'refuted'])], 'NOTE', 'abc1234', 'FOOT', true, 'plain', ['blocking' => 0, 'should_fix' => 0, 'questions' => 1, 'nits' => 1]);

    expect($body)->toBe("**No problems found.** 1 question needs an answer from a person. There is also 1 nit.\n\n**Questions**\n\n1. `a.php:3` Why?\n\nFrom the first check: 1 finding confirmed, 1 withdrawn.\n\n**Findings outside the diff**\n\n`a.php:3`\n\n**Nit.** Rename it.\n\n<details><summary>Traced through the code</summary>\n\nSeen in code.\n\n</details>\n\n<sub>Tests · found by logic (2 of 3 runs) and security</sub>\n\n**Earlier findings**\n\n- `a.php:3` nit: Rename it. The deep check withdrew this: Seen in code.\n\n1 more finding was left out to keep this comment short. It is stored with the check.\n\nThe first check requested changes for a finding that this check withdrew. A person should confirm and dismiss that request.\n\nNew commits arrived while this check ran, so Yak posted it as a comment on `abc1234`. Comment `/yak check` for the latest changes.\n\n<details><summary>How this check was done</summary>\n\nThe deep check ran because the change is large.\n\nThe first check said: Money.\n\nSpecialists: logic (2 runs), tests.\n\nIt checked 4 candidates: 1 reproduced, 1 traced, 1 refuted, 1 unproven.\n</details>\n\n<details><summary>For the reviewer</summary>\n\nSum.\n</details>\n\nNOTE\n\nFOOT");
});

it('says in one sentence what it did with the first review when it adds nothing', function (array $outcomes, string $sentence) {
    $candidates = array_map(fn (string $outcome): DeepReviewCandidate => reviewsG2Candidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => $outcome]), $outcomes);

    $body = DeepReviewBody::review(reviewsG2BodyPlan(), new DeepReviewResult('Sum.', [], $candidates), [], [], 0, [], '', null, '');

    expect($body)->toContain("\n\n{$sentence}\n\n")->not->toContain('#### ')->not->toContain('left out')->not->toContain('Specialists:');
})->with([
    'both' => [['refuted', 'traced'], 'No further findings. It confirmed 1 finding from the first check and withdrew 1.'],
    'confirmed' => [['traced', 'traced'], 'No further findings. It confirmed 2 findings from the first check.'],
    'withdrawn' => [['refuted'], 'No further findings. It withdrew 1 finding from the first check.'],
    'neither' => [[], 'No further findings.'],
]);

it('replies on a first-review thread according to the outcome', function () {
    $fast = fn (string $outcome, array $with = []): DeepReviewCandidate => reviewsG2Candidate($with + ['source' => 'fast', 'fast_finding' => 1, 'outcome' => $outcome]);

    expect(DeepReviewBody::fastReply($fast('traced')))->toBe("**Confirmed by tracing.** The deep check followed the code path and this finding holds.\n\n<details><summary>Proof</summary>\n\nSeen in code.\n</details>")
        ->and(DeepReviewBody::fastReply($fast('traced'), 'plain'))->toBe("**Confirmed.** Yak traced this through the code.\n\n<details><summary>Traced through the code</summary>\n\nSeen in code.\n\n</details>")
        ->and(DeepReviewBody::fastReply($fast('refuted')))->toStartWith('**Withdrawn.** Seen in code.')
        ->and(DeepReviewBody::fastReply($fast('unproven', ['question' => 'Why?'])))->toBeNull();
});

it('reads an untrusted candidate, demoting what has no proof', function () {
    $reproduced = reviewsG2Candidate(['outcome' => 'reproduced', 'proof_command' => 'run']);
    $unproven = reviewsG2Candidate(['evidence' => null]);
    $asked = reviewsG2Candidate(['evidence' => null, 'question' => 'Really?']);

    expect($reproduced->outcome)->toBe('traced')
        ->and($unproven)->outcome->toBe('unproven')->question->toBe('Is this a real problem? nit: Rename it.')
        ->and($asked->question)->toBe('Really?')
        ->and(reviewsG2Candidate(['line' => '12'])->line)->toBe(12)
        ->and(reviewsG2Candidate(['line' => 'about 12'])->line)->toBe(0)
        ->and(reviewsG2Candidate(['raised_by' => ['logic#1', 7]])->raisedBy)->toBe(['logic#1'])
        ->and(reviewsG2Candidate(['severity' => 'must_fix'])->isSerious())->toBeTrue()
        ->and(reviewsG2Candidate()->isSerious())->toBeFalse()
        ->and(mb_strlen(reviewsG2Candidate(['proof_script' => ['path' => 't.php', 'content' => str_repeat('a', 30000)]])->proofScript))->toBe(20000);
});

it('keeps a suggestion only as one original and one suggestion block', function (string $text, ?string $kept) {
    expect(reviewsG2Candidate(['suggestion' => $text])->suggestion)->toBe($kept);
})->with([
    'a pair' => ["\n" . REVIEWS_G2_PAIR . "\n", REVIEWS_G2_PAIR],
    'prose before' => ["Try:\n" . REVIEWS_G2_PAIR, null],
    'one block' => ["```suggestion\nb\n```", null],
    'a fence inside' => ["```original\n```\n```\n```suggestion\nb\n```", null],
]);
