<?php

use App\Agents\ClaudeCodeOutputParser;
use App\DataTransferObjects\AgentRunRequest;

it('reads every field of a result payload', function (bool $isError, string $text, float $cost) {
    $json = json_encode(['result' => $text, 'cost_usd' => $cost, 'session_id' => 'sess_1', 'num_turns' => 15, 'duration_ms' => 120000, 'is_error' => $isError]);

    $result = ClaudeCodeOutputParser::parse($json);

    expect($result->sessionId)->toBe('sess_1')
        ->and($result->resultSummary)->toBe($text)
        ->and($result->costUsd)->toBe($cost)
        ->and($result->numTurns)->toBe(15)
        ->and($result->durationMs)->toBe(120000)
        ->and($result->isError)->toBe($isError)
        ->and($result->clarificationQuestions)->toBe([])
        ->and($result->rawOutput)->toBe($json);
})->with([
    'success' => [false, 'Fixed the bug successfully', 2.5],
    'error' => [true, 'Budget exceeded', 5.0],
]);

it('takes result_summary as an alias and reads missing numbers as zero', function () {
    $result = ClaudeCodeOutputParser::parse(json_encode(['result_summary' => 'Alternate key', 'session_id' => 'sess_4']));

    expect($result->resultSummary)->toBe('Alternate key')
        ->and($result->costUsd)->toBe(0.0)
        ->and($result->numTurns)->toBe(0)
        ->and($result->durationMs)->toBe(0)
        ->and($result->isError)->toBeFalse();
});

it('returns a failure when the output is not JSON', function () {
    $result = ClaudeCodeOutputParser::parse('this is not json');

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toBe('Claude Code returned malformed output')
        ->and($result->rawOutput)->toBe('this is not json')
        ->and($result->sessionId)->toBe('');
});

it('says that the API was down when a one-shot run ends on it, with or without the type of the line', function (array $type) {
    $stop = ClaudeCodeOutputParser::parse(json_encode([...$type, 'result' => 'API Error: 529 Overloaded', 'session_id' => 'sess_5', 'is_error' => true, 'api_error_status' => 529]))->stop();

    expect($stop->summary)->toStartWith("Claude's API was overloaded and did not answer")
        ->and($stop->detail)->toBe('API Error: 529 Overloaded');
})->with([[['type' => 'result']], [[]]]);

it('drops the internal lines from the result summary', function () {
    $result = ClaudeCodeOutputParser::parse(json_encode(['result' => "Fixed the bug.\n\nVisual capture: done (real flow)\n\nGenerated with [Claude Code](https://claude.com/claude-code)", 'session_id' => 's']));

    expect($result->resultSummary)->toBe('Fixed the bug.');
});

it('reads the questions of a clarification block', function () {
    $options = [['label' => 'Only on rejection', 'description' => 'Requests are blocked.'], ['label' => 'Also at 0']];
    $text = "I found two problems.\n\n```clarification\n" . json_encode(['questions' => [
        ['id' => 'payg', 'header' => 'PAYG trigger', 'question' => 'Only on rejection?', 'options' => $options],
        ['id' => 'demo', 'header' => 'Demo accounts', 'question' => 'Include demo?', 'multi_select' => true, 'options' => $options],
    ]]) . "\n```";

    $result = ClaudeCodeOutputParser::parse(json_encode(['result' => $text]));

    expect($result->needsClarification())->toBeTrue()
        ->and(array_column($result->clarificationQuestions, 'id'))->toBe(['payg', 'demo'])
        ->and(array_column($result->clarificationQuestions, 'multiSelect'))->toBe([false, true]);
});

it('keeps the valid questions of the last clarification block, without repeats and at most six', function () {
    $ask = fn (string $id, int $options = 2): array => ['id' => $id, 'question' => 'Q?', 'options' => array_slice([['label' => 'a'], ['label' => 'b']], 0, $options)];
    $block = fn (array $questions): string => "```clarification\n" . json_encode(['questions' => $questions]) . "\n```";
    $revised = [$ask('bad', 1), 'not a question', ...array_map(fn (int $number): array => $ask("q{$number}"), range(1, 5)), $ask('q1'), $ask('q6'), $ask('q7')];

    $result = ClaudeCodeOutputParser::parse(json_encode(['result' => $block([$ask('first')]) . "\n\nRevised:\n" . $block($revised)]));

    expect($result->clarificationQuestions)->toBeList()
        ->and(array_column($result->clarificationQuestions, 'id'))->toBe(['q1', 'q2', 'q3', 'q4', 'q5', 'q6']);
});

it('asks nothing for any other shape', function (array $payload) {
    $result = ClaudeCodeOutputParser::parse(json_encode($payload));

    expect($result->needsClarification())->toBeFalse()
        ->and($result->isError)->toBeFalse();
})->with([
    'old snake case block' => [['result' => "```json\n{\"clarification_needed\": true, \"options\": [\"A\", \"B\"]}\n```"]],
    'old camel case block' => [['result' => "```json\n{\"clarificationNeeded\": true, \"clarificationOptions\": [\"A\", \"B\"]}\n```"]],
    'top-level key' => [['result' => 'x', 'clarification_needed' => true, 'options' => ['A', 'B']]],
    'malformed block' => [['result' => "```clarification\n{not json\n```"]],
]);

it('strips the clarification block from a summary', function () {
    expect(ClaudeCodeOutputParser::stripClarificationBlock("Findings here.\n\n```clarification\n{\"questions\": []}\n```\n"))->toBe('Findings here.');
});

it('takes the ci_diagnosis block out of the summary, also a malformed one', function (string $block, ?array $diagnosis) {
    $result = ClaudeCodeOutputParser::parse(json_encode(['result' => "Opened the change.\n\n```ci_diagnosis\n{$block}\n```", 'session_id' => 's']));

    expect($result->ciDiagnosis)->toBe($diagnosis)
        ->and($result->resultSummary)->toBe('Opened the change.');
})->with([
    'valid' => ['{"why": "The audit finds two advisories.", "next": "Upgrade the package."}', ['why' => 'The audit finds two advisories.', 'next' => 'Upgrade the package.']],
    'malformed' => ['not json', null],
]);

it('reads the wrong_repository verdict', function (string $text, bool $isWrong, ?string $reason, ?string $suggested) {
    $result = ClaudeCodeOutputParser::parse(json_encode(['result' => $text, 'session_id' => 's1']));

    expect($result->wrongRepository)->toBe($isWrong)
        ->and($result->wrongRepositoryReason)->toBe($reason)
        ->and($result->suggestedRepository)->toBe($suggested);
})->with([
    'with a suggestion' => ["Elsewhere.\n\n```wrong_repository\n{\"reason\": \"There is no billing code here.\", \"suggested_repository\": \"Acme/billing\"}\n```", true, 'There is no billing code here.', 'Acme/billing'],
    'null suggestion' => ["```wrong_repository\n{\"reason\": \"Not here.\", \"suggested_repository\": null}\n```", true, 'Not here.', null],
    'no block' => ['All done.', false, null, null],
    'malformed block' => ["```wrong_repository\nnot json\n```", false, null, null],
]);

it('reads the preview manifest block, or null without a valid one', function (string $text, ?array $manifest) {
    expect(ClaudeCodeOutputParser::extractPreviewManifest($text))->toBe($manifest);
})->with([
    'fenced block' => [
        "Setup complete.\n\n```preview_manifest\n{\n  \"port\": 80,\n  \"health_probe_path\": \"/up\",\n  \"cold_start\": \"docker compose up -d\",\n  \"checkout_refresh\": \"docker compose restart web\"\n}\n```\n\nAll done.",
        ['port' => 80, 'health_probe_path' => '/up', 'cold_start' => 'docker compose up -d', 'checkout_refresh' => 'docker compose restart web'],
    ],
    'no block' => ['just prose, no JSON', null],
    'malformed JSON' => ["```preview_manifest\n{not json}\n```", null],
]);

it('keeps the subagents on the copies of a run request', function () {
    $request = new AgentRunRequest('p', 's', 'yak-review-1', 60, 5.0, 50, 'sonnet', agents: ['a' => ['description' => 'd', 'prompt' => 'p', 'model' => 'fable', 'tools' => [], 'maxTurns' => 1]]);

    expect($request->withoutResume()->agents)->toBe($request->agents)
        ->and($request->withStagedAttachments('x')->agents)->toBe($request->agents);
});
