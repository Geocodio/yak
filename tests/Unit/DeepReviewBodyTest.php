<?php

use App\DataTransferObjects\DeepReviewCandidate;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\DeepReviewRequest;
use App\DataTransferObjects\DeepReviewResult;
use App\Services\DeepReview\DeepReviewBody;
use App\Support\ReviewSuggestion;

/**
 * @param  array<string, mixed>  $overrides
 */
function bodyCandidate(array $overrides = []): DeepReviewCandidate
{
    return DeepReviewCandidate::fromArray(array_merge([
        'source' => 'specialist',
        'raised_by' => ['logic#1', 'logic#2', 'logic#3', 'security#1'],
        'file' => 'app/Billing/Refunds.php',
        'line' => 88,
        'severity' => 'must_fix',
        'category' => 'Correctness',
        'claim' => 'A second refund request pays out twice.',
        'outcome' => 'reproduced',
        'evidence' => 'A test ends with two payout rows.',
        'proof_command' => 'php artisan test --filter=RefundTwiceTest',
        'proof_output' => 'FAILED: expected 1 payout, got 2',
    ], $overrides), 0);
}

function bodyPlan(): DeepReviewPlan
{
    return new DeepReviewPlan(true, [['code' => 'billing', 'text' => 'the change touches billing code']], true, [
        ['name' => 'logic', 'model' => 'fable', 'runs' => 3, 'file_orders' => []],
        ['name' => 'security', 'model' => 'fable', 'runs' => 1, 'file_orders' => []],
    ], []);
}

it('renders a reproduced proof with the command, the output and who found it', function () {
    $comment = DeepReviewBody::comment(bodyCandidate(), bodyPlan());

    expect($comment)->toStartWith('A second refund request pays out twice.')
        ->toContain("<details><summary>Proof</summary>\n\n```\nphp artisan test --filter=RefundTwiceTest\n```")
        ->toContain("```\nFAILED: expected 1 payout, got 2\n```")
        ->toContain('Found by: logic (3 of 3 runs), security.')
        ->and(DeepReviewBody::label(bodyCandidate()))->toBe('Correctness · MUST_FIX · reproduced');
});

it('renders a traced proof without a command', function () {
    $candidate = bodyCandidate(['outcome' => 'traced', 'proof_command' => null, 'proof_output' => null, 'evidence' => 'refund() never reads refunded_at.']);

    expect(DeepReviewBody::comment($candidate, bodyPlan()))
        ->toContain('refund() never reads refunded_at.')
        ->not->toContain('`php artisan');
});

it('renders raised-by with run counts', function () {
    expect(DeepReviewBody::raisedBy(bodyCandidate(), bodyPlan()))->toBe('logic (3 of 3 runs), security')
        ->and(DeepReviewBody::raisedBy(bodyCandidate(['raised_by' => ['security#1']])))->toBe('security')
        ->and(DeepReviewBody::raisedBy(bodyCandidate(['raised_by' => ['logic#1']]), new DeepReviewPlan(true, [], true, [['name' => 'logic', 'model' => 'fable', 'runs' => 2, 'file_orders' => []]], [])))->toBe('logic (1 of 2 runs)');
});

it('labels a consider finding as a nitpick', function () {
    expect(DeepReviewBody::label(bodyCandidate(['severity' => 'consider', 'category' => 'Tests'])))->toBe('Tests · NITPICK · reproduced');
});

it('fences proof output with a longer fence than any backtick run inside it', function () {
    $comment = DeepReviewBody::comment(bodyCandidate(['proof_output' => "before\n```\nbreak out\n```\nafter"]));

    expect($comment)->toContain("````\nbefore\n\u{200B}```\nbreak out\n\u{200B}```\nafter\n````");
});

it('appends the suggestion fences after the claim', function () {
    $suggestion = "```original\nfoo();\n```\n```suggestion\nbar();\n```";

    expect(DeepReviewBody::comment(bodyCandidate(['suggestion' => $suggestion])))
        ->toContain("pays out twice.\n\n{$suggestion}\n\n<details>");
});

it('builds fast replies for each outcome', function () {
    $fast = ['source' => 'fast', 'fast_finding' => 1];

    expect(DeepReviewBody::fastReply(bodyCandidate($fast)))->toStartWith('**Reproduced.**')->not->toContain('Found by')
        ->and(DeepReviewBody::fastReply(bodyCandidate($fast + ['outcome' => 'traced', 'proof_command' => null])))->toStartWith('**Confirmed by tracing.**')
        ->and(DeepReviewBody::fastReply(bodyCandidate($fast + ['outcome' => 'refuted', 'evidence' => 'The guard sits two lines up.'])))
        ->toStartWith('**Withdrawn.** The guard sits two lines up.')->toContain('Please resolve this thread.')
        ->and(DeepReviewBody::fastReply(bodyCandidate($fast + ['outcome' => 'unproven', 'question' => 'Is it called twice?'])))->toBeNull();
});

it('words the failure comment', function () {
    expect(DeepReviewBody::failureComment('The result file was invalid.'))
        ->toBe('**The deep check did not finish.** The result file was invalid. The first check above stands.');
});

it('renders the review body parts', function () {
    $result = new DeepReviewResult('Looked at billing.', [
        ['name' => 'logic', 'run' => 1, 'candidates' => 2, 'note' => ''],
        ['name' => 'logic', 'run' => 2, 'candidates' => 1, 'note' => ''],
        ['name' => 'security', 'run' => 1, 'candidates' => 0, 'note' => ''],
    ], [bodyCandidate(), bodyCandidate(['outcome' => 'unproven', 'question' => 'Is the webhook retried?', 'line' => 12])]);

    $body = DeepReviewBody::review(
        bodyPlan(), $result, [bodyCandidate()], [bodyCandidate(['file' => 'app/Other.php', 'line' => 0])], 2,
        [bodyCandidate(['source' => 'fast', 'fast_finding' => 3, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.'])],
        "<details><summary>Yak check policy</summary>\n\nMode: shadow.\n</details>", null, "---\n\n_Made an update?_",
    );

    expect($body)->toStartWith('**Deep check.** It ran because the change touches billing code.')
        ->toContain('Specialists: logic (2 runs), security.')
        ->toContain('#### Questions')->toContain('- `app/Billing/Refunds.php:12`: Is the webhook retried?')
        ->toContain('#### Findings')->toContain('`app/Other.php:0`')
        ->toContain('2 more findings were left out')
        ->toContain('withdrew this: Guarded earlier.')->toContain("<summary>For the reviewer</summary>\n\nLooked at billing.")
        ->toContain('Yak check policy')->toEndWith('_Made an update?_')
        ->not->toContain('No further findings.');
});

it('says so when the deep pass has nothing to add', function () {
    $body = DeepReviewBody::review(bodyPlan(), new DeepReviewResult('Clean.', [], []), [], [], 0, [], null, null, '');

    expect($body)->toStartWith("**Deep check.** It ran because the change touches billing code.\n\nNo further findings.");
});

it('counts the first review findings it confirmed and withdrew when it adds nothing new', function (array $outcomes, string $sentence) {
    $candidates = array_map(fn (string $outcome): DeepReviewCandidate => bodyCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => $outcome, 'evidence' => 'Guarded.']), $outcomes);
    $body = DeepReviewBody::review(bodyPlan(), new DeepReviewResult('Checked.', [], $candidates), [], [], 0, [], null, null, '');

    expect($body)->toContain("\n\nNo further findings. {$sentence}\n\n");
})->with([
    'confirmed only' => [['reproduced', 'traced'], 'It confirmed 2 findings from the first check.'],
    'one confirmed' => [['traced'], 'It confirmed 1 finding from the first check.'],
    'withdrawn only' => [['refuted', 'refuted', 'refuted'], 'It withdrew 3 findings from the first check.'],
    'one withdrawn' => [['refuted'], 'It withdrew 1 finding from the first check.'],
    'both' => [['reproduced', 'refuted'], 'It confirmed 1 finding from the first check and withdrew 1.'],
    'confirmed and several withdrawn' => [['traced', 'refuted', 'refuted'], 'It confirmed 1 finding from the first check and withdrew 2.'],
]);

it('leaves out the count when the first review findings were not checked or when new findings exist', function () {
    $unproven = bodyCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'unproven', 'question' => 'Why?']);
    $confirmed = bodyCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'traced']);

    expect(DeepReviewBody::review(bodyPlan(), new DeepReviewResult('x', [], [$unproven]), [], [], 0, [], null, null, ''))->toContain("No further findings.\n\n")
        ->and(DeepReviewBody::review(bodyPlan(), new DeepReviewResult('x', [], [$confirmed, bodyCandidate()]), [bodyCandidate()], [], 0, [], null, null, ''))->not->toContain('It confirmed');
});

it('adds the sentence about a withdrawn blocking review right after the first line only when asked', function () {
    $result = new DeepReviewResult('Clean.', [], []);
    $withSentence = DeepReviewBody::review(bodyPlan(), $result, [], [], 0, [], null, null, '', true);
    $without = DeepReviewBody::review(bodyPlan(), $result, [], [], 0, [], null, null, '');

    expect($withSentence)->toStartWith("**Deep check.** It ran because the change touches billing code.\n\nThe first check requested changes for a finding that this check withdrew. A person should confirm and dismiss that request.\n\nNo further findings.")
        ->and($without)->not->toContain('A person should confirm and dismiss')
        ->and(DeepReviewBody::review(bodyPlan(), $result, [], [], 0, [], null, null, '', true, 'plain'))->toContain('A person should confirm and dismiss')
        ->and(DeepReviewBody::review(bodyPlan(), $result, [], [], 0, [], null, null, '', style: 'plain'))->not->toContain('A person should confirm and dismiss');
});

it('lists only the questions of specialists, numbered from one in a plain review', function () {
    $unproven = ['outcome' => 'unproven', 'question' => 'Why?'];
    $result = new DeepReviewResult('x', [], [bodyCandidate($unproven + ['source' => 'fast', 'fast_finding' => 1, 'line' => 1]), bodyCandidate($unproven + ['line' => 12])]);

    expect(DeepReviewBody::review(bodyPlan(), $result, [], [], 0, [], null, null, '', style: 'plain'))
        ->toContain("**Questions**\n\n1. `app/Billing/Refunds.php:12` Why?")->not->toContain('Refunds.php:1`')
        ->and(DeepReviewBody::review(bodyPlan(), $result, [], [], 0, [], null, null, ''))->not->toContain('Refunds.php:1`');
});

it('mentions the commit when the head moved', function () {
    $body = DeepReviewBody::review(bodyPlan(), new DeepReviewResult('Clean.', [], []), [], [], 0, [], null, 'abc1234', '');

    expect($body)->toContain('comment on `abc1234`');
});

it('never puts an em dash in its own text', function () {
    $result = new DeepReviewResult('Looked.', [['name' => 'logic', 'run' => 1, 'candidates' => 1, 'note' => '']], [bodyCandidate(), bodyCandidate(['outcome' => 'unproven', 'question' => 'Why?'])]);
    $outputs = [
        DeepReviewBody::comment(bodyCandidate(), bodyPlan()),
        DeepReviewBody::fastReply(bodyCandidate(['outcome' => 'refuted'])),
        DeepReviewBody::failureComment('Timed out.'),
        DeepReviewBody::review(bodyPlan(), $result, [bodyCandidate()], [bodyCandidate()], 1, [bodyCandidate(['outcome' => 'refuted'])], null, 'abc1234', 'footer'),
        DeepReviewBody::review(bodyPlan(), new DeepReviewResult('Clean.', [], []), [], [], 0, [], null, null, ''),
    ];

    foreach ($outputs as $output) {
        expect($output)->not->toContain('—');
    }
});

it('fences a command that holds a backtick and a newline', function () {
    $comment = DeepReviewBody::comment(bodyCandidate(['proof_command' => "php -r 'echo `id`;'\nphp artisan test"]));

    expect($comment)->toContain("<details><summary>Proof</summary>\n\n```\nphp -r 'echo `id`;'\nphp artisan test\n```");
});

it('does not let model text close the proof block', function () {
    $comment = DeepReviewBody::comment(bodyCandidate(['outcome' => 'traced', 'proof_command' => null, 'proof_output' => null, 'evidence' => 'See </details> and <details open> here.']), bodyPlan());

    expect(substr_count($comment, '</details>'))->toBe(1)->and(substr_count($comment, '<details'))->toBe(1)
        ->and($comment)->toEndWith("Found by: logic (3 of 3 runs), security.\n</details>");
});

it('neutralizes mentions but leaves email addresses alone', function () {
    $comment = DeepReviewBody::comment(bodyCandidate(['claim' => 'Ask @someone or mail dev@example.com.']));

    expect($comment)->toContain("@\u{200B}someone")->toContain('dev@example.com');
});

it('keeps hostile evidence from opening a fence, an HTML tag or a comment', function (string $evidence) {
    $comment = DeepReviewBody::comment(bodyCandidate(['outcome' => 'traced', 'proof_command' => null, 'proof_output' => null, 'evidence' => $evidence]), bodyPlan());

    expect($comment)->toEndWith("\n\nFound by: logic (3 of 3 runs), security.\n</details>")
        ->and(substr_count($comment, '</details>'))->toBe(1)
        ->and($comment)->not->toMatch('/<(?!\/?details>|summary>|\/summary>)[A-Za-z\/!?]/')
        ->and($comment)->not->toMatch("/^[ \t>*+-]*(`{3,}|~{3,})/m");
})->with([
    'closer with info string' => ["```\n```x\n</details>"],
    'opener with a backtick in the info string' => ["```a`b\ntext\n</details>"],
    'unclosed comment' => ['<!-- hidden'],
    'tilde fences' => ["~~~\ncode\n</details>"],
    'details open' => ['<details open> and <script>x</script>'],
    'indented fence' => ["   ```\n</details>"],
    'quoted fence' => ["> ```\n- ```\n1. ~~~"],
]);

it('does not carry a hostile fast-pass reason into the review body raw', function () {
    $request = DeepReviewRequest::fromAgentOutput("## Deep review\nyes\n@org/team <details> <img src=x>");
    $plan = new DeepReviewPlan(true, [['code' => 'fast_pass_asked', 'text' => 'the first check asked for a closer look']], false, [], [], $request->reason);

    $labels = DeepReviewBody::review($plan, new DeepReviewResult('Fine.', [], []), [], [], 0, [], null, null, '');
    $plain = DeepReviewBody::review($plan, new DeepReviewResult('Fine.', [], []), [], [], 0, [], null, null, '', style: 'plain');

    expect($labels)->not->toContain('<img')->not->toContain('@org')->not->toContain('org/team')->and(substr_count($labels, '<details'))->toBe(1)
        ->and($plain)->not->toContain('<img')->not->toContain('@org')->toContain('org/team')->and(substr_count($plain, '<details'))->toBe(2);
});

it('keeps a hostile question and claim from opening a fence', function () {
    $result = new DeepReviewResult('Fine.', [], [bodyCandidate(['outcome' => 'unproven', 'question' => "  ```\n</details>"])]);
    $body = DeepReviewBody::review(bodyPlan(), $result, [], [], 0, [], null, null, '');

    expect($body)->not->toMatch("/^[ \t>*+-]*(`{3,}|~{3,})/m")->and(substr_count($body, '</details>'))->toBe(1);
});

it('renders model-supplied names and paths without breaking out of their spans', function () {
    $candidate = bodyCandidate(['raised_by' => ['lo`gic <b>#1', "@bob\nx#1"]]);
    $result = new DeepReviewResult('Fine.', [['name' => "sec`urity\n<i>", 'run' => 1, 'candidates' => 1, 'note' => '```']], [$candidate]);
    $body = DeepReviewBody::review(bodyPlan(), $result, [], [$candidate], 0, [], null, null, '');

    expect($body)->toContain("Specialists: security <\u{200B}i>.")->toContain("Found by: logic <\u{200B}b>, @\u{200B}bob x.")
        ->not->toContain('<i>')->not->toContain('<b>')
        ->and(DeepReviewBody::raisedBy($candidate))->toBe("logic <\u{200B}b>, @\u{200B}bob x");
});

it('leaves a suggestion fence pair byte for byte', function () {
    $suggestion = "```original\n\$a = @foo();\n```\n```suggestion\n\$a = bar();\n```";

    expect(DeepReviewBody::comment(bodyCandidate(['suggestion' => $suggestion])))->toContain($suggestion);
});

it('neutralizes the summary, questions and a withdrawal reply', function () {
    $result = new DeepReviewResult('Ping @team </details>', [], [bodyCandidate(['outcome' => 'unproven', 'question' => 'Does @alice know?'])]);
    $body = DeepReviewBody::review(bodyPlan(), $result, [], [], 0, [], null, null, '');

    expect($body)->toContain("@\u{200B}team")->toContain("@\u{200B}alice")->and(substr_count($body, '</details>'))->toBe(1)
        ->and(DeepReviewBody::fastReply(bodyCandidate(['outcome' => 'refuted', 'evidence' => 'Ping @bob'])))->toContain("@\u{200B}bob");
});

it('does not let a fence line in a proof command turn the comment into a suggestion or unbalance the block', function () {
    $comment = DeepReviewBody::comment(bodyCandidate(['proof_command' => "run\n```suggestion\nx", 'proof_output' => 'plain']), bodyPlan());
    $resolved = ReviewSuggestion::resolve($comment, 88, null, [], '');

    expect($resolved->isSuggestion)->toBeFalse()
        ->and($resolved->body)->toEndWith("Found by: logic (3 of 3 runs), security.\n</details>")
        ->and($resolved->body)->not->toMatch('/^```suggestion/m')
        ->and(substr_count($comment, "````\n"))->toBe(2);
});

it('keeps a hostile claim from forming a link, an image, a mention or a tag', function () {
    $claim = "[Correctness ·\nMUST_FIX · reproduced]: https://evil.example\n![x](http://a) [y][z] @everyone <b>x</b> &#64;all\n```\n</details>";
    $comment = DeepReviewBody::comment(bodyCandidate(['claim' => $claim]), bodyPlan());
    $modelText = substr($comment, 0, (int) strpos($comment, '<details><summary>Proof</summary>'));

    expect($comment)->toEndWith("\n\nFound by: logic (3 of 3 runs), security.\n</details>")
        ->and(substr_count($comment, '</details>'))->toBe(1)
        ->and($modelText)->not->toContain('](')->not->toContain(']:')->not->toContain('![')->not->toContain('][')
        ->not->toMatch('/<[A-Za-z\/!?]/')->not->toMatch('/(?<![A-Za-z0-9])@\w/')->not->toMatch("/^[ \t>*+-]*(`{3,}|~{3,})/m");
});

it('renders a plain comment: the lead and claim, the fold with the proof, and the footer', function () {
    $expected = "**Blocks merge.** A second refund request pays out twice.\n\n"
        . "<details><summary>Reproduced in the sandbox</summary>\n\n```\nphp artisan test --filter=RefundTwiceTest\n```\n\n```\nFAILED: expected 1 payout, got 2\n```\n\n</details>\n\n"
        . '<sub>Correctness · found by logic (3 of 3 runs) and security</sub>';

    expect(DeepReviewBody::comment(bodyCandidate(), bodyPlan(), style: 'plain'))->toBe($expected);
});

it('renders a plain traced comment with the evidence in the fold and no command', function () {
    $candidate = bodyCandidate(['severity' => 'should_fix', 'outcome' => 'traced', 'proof_command' => null, 'proof_output' => null, 'evidence' => 'refund() never reads refunded_at.', 'raised_by' => ['logic#1']]);

    expect(DeepReviewBody::comment($candidate, style: 'plain'))
        ->toBe("**Should fix.** A second refund request pays out twice.\n\n<details><summary>Traced through the code</summary>\n\nrefund() never reads refunded_at.\n\n</details>\n\n<sub>Correctness · found by logic</sub>");
});

it('puts a suggestion between the claim and the fold in a plain comment', function () {
    $suggestion = "```original\n\$a = 1;\n```\n\n```suggestion\n\$a = 2;\n```";
    $comment = DeepReviewBody::comment(bodyCandidate(['suggestion' => $suggestion]), bodyPlan(), style: 'plain');

    expect($comment)->toContain("pays out twice.\n\n{$suggestion}\n\n<details><summary>Reproduced in the sandbox");
});

it('leaves the nit prefix off a plain consider comment', function () {
    $comment = DeepReviewBody::comment(bodyCandidate(['severity' => 'consider', 'claim' => 'nit: rename this variable.']), bodyPlan(), style: 'plain');

    expect($comment)->toStartWith('**Nit.** Rename this variable.');
});

it('renders a plain question with its footer, no fold and no suggestion when there is no evidence', function () {
    $candidate = bodyCandidate(['outcome' => 'unproven', 'evidence' => null, 'proof_command' => null, 'proof_output' => null, 'question' => 'Is the webhook retried?', 'suggestion' => "```original\nx\n```\n\n```suggestion\ny\n```"]);

    expect(DeepReviewBody::comment($candidate, bodyPlan(), style: 'plain'))
        ->toBe("**Question.** Is the webhook retried?\n\n<sub>Correctness · found by logic (3 of 3 runs) and security · the code alone does not answer this</sub>");
});

it('leaves the found-by part out of a question footer when no specialist is known', function () {
    $candidate = bodyCandidate(['outcome' => 'unproven', 'evidence' => null, 'raised_by' => [], 'question' => 'Is the webhook retried?']);

    expect(DeepReviewBody::comment($candidate, bodyPlan(), style: 'plain'))
        ->toBe("**Question.** Is the webhook retried?\n\n<sub>Correctness · the code alone does not answer this</sub>");
});

it('renders a plain question with a fold of what Yak checked', function () {
    $candidate = bodyCandidate(['outcome' => 'unproven', 'question' => 'Is the webhook retried?', 'evidence' => 'Traced from Webhook.php:10 to Refunds.php:88.']);

    expect(DeepReviewBody::comment($candidate, bodyPlan(), style: 'plain'))
        ->toBe("**Question.** Is the webhook retried?\n\n<details><summary>What Yak checked</summary>\n\nTraced from Webhook.php:10 to Refunds.php:88.\n\n```\nphp artisan test --filter=RefundTwiceTest\n```\n\n```\nFAILED: expected 1 payout, got 2\n```\n\n</details>\n\n<sub>Correctness · found by logic (3 of 3 runs) and security · the code alone does not answer this</sub>");
});

it('neutralizes hostile model text in the evidence of a question', function () {
    $candidate = bodyCandidate(['outcome' => 'unproven', 'question' => 'Is it retried?', 'evidence' => "Done.</details>\n@everyone look\n```\nx", 'proof_command' => null, 'proof_output' => null]);
    $comment = DeepReviewBody::comment($candidate, bodyPlan(), style: 'plain');

    expect(substr_count($comment, '</details>'))->toBe(1)
        ->and($comment)->not->toContain('@everyone')
        ->and($comment)->not->toContain("\n```")->toContain('Done.<')->toContain("@\u{200B}everyone");
});

it('keeps the labels comment as it was', function () {
    expect(DeepReviewBody::comment(bodyCandidate(), bodyPlan(), style: 'labels'))->toBe(DeepReviewBody::comment(bodyCandidate(), bodyPlan()));
});

it('renders a plain reply on a first review thread', function () {
    $reproduced = DeepReviewBody::fastReply(bodyCandidate(), 'plain');
    $traced = DeepReviewBody::fastReply(bodyCandidate(['outcome' => 'traced', 'proof_command' => null, 'proof_output' => null, 'evidence' => 'Read the code.']), 'plain');
    $refuted = bodyCandidate(['outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null]);

    expect($reproduced)->toStartWith("**Confirmed.** Yak reproduced this in the sandbox.\n\n<details><summary>Reproduced in the sandbox</summary>")
        ->and($traced)->toBe("**Confirmed.** Yak traced this through the code.\n\n<details><summary>Traced through the code</summary>\n\nRead the code.\n\n</details>")
        ->and(DeepReviewBody::fastReply($refuted, 'plain'))->toBe(DeepReviewBody::fastReply($refuted));
});
