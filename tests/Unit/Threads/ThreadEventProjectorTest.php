<?php

use App\Services\Threads\ThreadEventProjector;

it('projects a tool result over 4000 characters as truncated', function () {
    $line = ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'is_error' => false, 'content' => str_repeat('x', 5000)]]]];

    $events = (new ThreadEventProjector)->project($line);

    expect($events)->toHaveCount(1)
        ->and($events[0]['type'])->toBe('entry')
        ->and($events[0]['data']['role'])->toBe('tool_result')
        ->and($events[0]['data']['toolUseId'])->toBe('t1')
        ->and(strlen($events[0]['data']['text']))->toBe(4000)
        ->and($events[0]['data']['truncated'])->toBeTrue();
});

it('keeps 20000 characters of a query result', function (string $firstKey) {
    $answer = "<data boundary=\"abc\">\n{{$firstKey},\"rows\":[" . str_repeat('[1],', 6000);
    $line = ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => [['type' => 'text', 'text' => $answer]]]]]];

    $data = (new ThreadEventProjector)->project($line)[0]['data'];

    expect(strlen($data['text']))->toBe(20000)
        ->and($data['truncated'])->toBeTrue();
})->with(['a query' => '"query_handle":"h1"', 'a saved question' => '"returned":6000']);

it('projects assistant blocks, init and result lines', function () {
    $projector = new ThreadEventProjector;

    $assistant = $projector->project(['type' => 'assistant', 'message' => ['id' => 'm1', 'content' => [
        ['type' => 'thinking', 'thinking' => 'hm'],
        ['type' => 'text', 'text' => 'Hi'],
        ['type' => 'tool_use', 'id' => 't1', 'name' => 'Bash', 'input' => ['command' => 'ls']],
    ]]]);

    expect($assistant[0]['data']['blocks'])->toBe([
        ['type' => 'thinking', 'text' => 'hm'],
        ['type' => 'text', 'text' => 'Hi', 'html' => "<p>Hi</p>\n"],
        ['type' => 'tool_use', 'id' => 't1', 'name' => 'Bash', 'input' => ['command' => 'ls']],
    ])
        ->and($projector->project(['type' => 'system', 'subtype' => 'init', 'session_id' => 's1', 'model' => 'opus'])[0]['data'])->toBe(['role' => 'system', 'subtype' => 'init', 'model' => 'opus', 'sessionId' => 's1'])
        ->and($projector->project(['type' => 'result', 'is_error' => true, 'result' => 'bad'])[0]['data']['isError'])->toBeTrue()
        ->and($projector->project(['type' => 'rate_limit_event']))->toBe([]);
});

it('resets the stream only for a synthetic user message while a block is open', function () {
    $line = ['type' => 'user', 'isSynthetic' => true, 'message' => ['content' => 'cut off']];
    $projector = new ThreadEventProjector;

    expect($projector->project($line, true))->toBe([['type' => 'stream.reset', 'data' => []]])
        ->and($projector->project($line, false))->toBe([]);
});

it('projects a prompt line with a uuid as a user entry and ignores one without', function () {
    $projector = new ThreadEventProjector;
    $line = ['type' => 'user', 'uuid' => 'u1', 'message' => ['content' => [['type' => 'text', 'text' => 'Fix it']]]];

    expect($projector->project($line)[0]['data'])->toBe(['role' => 'user', 'uuid' => 'u1', 'text' => 'Fix it', 'kind' => 'prompt'])
        ->and($projector->project(['type' => 'user', 'message' => ['content' => 'hi']]))->toBe([]);
});

it('drops the marker the CLI writes for messages an interrupt dropped', function () {
    $line = ['type' => 'user', 'uuid' => 'u2', 'message' => ['content' => [['type' => 'text', 'text' => '[Request interrupted by user]']]]];

    expect((new ThreadEventProjector)->project($line))->toBe([]);
});

it('extracts text and thinking deltas from stream events and leaves tool input out', function () {
    $projector = new ThreadEventProjector;
    $make = fn (array $delta, int $index = 2): array => ['type' => 'stream_event', 'api_message_id' => 'm1', 'event' => ['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta]];

    expect($projector->delta($make(['type' => 'text_delta', 'text' => 'Hi'])))->toBe(['index' => 2, 'kind' => 'text', 'text' => 'Hi'])
        ->and($projector->delta($make(['type' => 'thinking_delta', 'thinking' => 'hm']))['kind'])->toBe('thinking')
        ->and($projector->delta($make(['type' => 'input_json_delta', 'partial_json' => '{"a"'])))->toBeNull()
        ->and($projector->delta($make(['type' => 'signature_delta'])))->toBeNull()
        ->and($projector->delta(['type' => 'assistant']))->toBeNull()
        ->and($projector->project($make(['type' => 'text_delta', 'text' => 'x'])))->toBe([]);
});

it('ignores stream lines written by an agent', function () {
    $projector = new ThreadEventProjector;
    $line = ['type' => 'stream_event', 'parent_tool_use_id' => 'toolu_1', 'api_message_id' => 'm1', 'event' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'x']]];

    expect($projector->delta($line))->toBeNull()
        ->and($projector->streamEvent($line))->toBeNull()
        ->and($projector->streamEvent([...$line, 'parent_tool_use_id' => null, 'agent_id' => 'a1']))->toBeNull();
});

it('reads the message id from the line or from message_start', function () {
    $projector = new ThreadEventProjector;
    $start = ['type' => 'stream_event', 'event' => ['type' => 'message_start', 'message' => ['id' => 'msg_1']]];

    expect($projector->streamEvent($start))->toBe(['type' => 'message_start', 'index' => 0, 'messageId' => 'msg_1'])
        ->and($projector->streamEvent([...$start, 'api_message_id' => 'msg_2'])['messageId'])->toBe('msg_2')
        ->and($projector->streamEvent(['type' => 'assistant']))->toBeNull();
});

it('renders assistant text and result text as markdown html', function () {
    $projector = new ThreadEventProjector;

    $assistant = $projector->project(['type' => 'assistant', 'message' => ['id' => 'm1', 'content' => [['type' => 'text', 'text' => "## Done\n\nUsed `code` and **bold**"]]]]);
    $result = $projector->project(['type' => 'result', 'result' => '## Done']);

    expect($assistant[0]['data']['blocks'][0]['html'])->toContain('<h2>Done</h2>', '<code>code</code>', '<strong>bold</strong>')
        ->and($result[0]['data']['html'])->toContain('<h2>Done</h2>');
});

it('adds html to stored assistant entries that lack it and keeps existing html', function () {
    $data = (new ThreadEventProjector)->withHtml(['role' => 'assistant', 'blocks' => [
        ['type' => 'text', 'text' => '## Old'],
        ['type' => 'text', 'text' => 'kept', 'html' => '<p>kept</p>'],
        ['type' => 'thinking', 'text' => 'hm'],
    ]]);

    expect($data['blocks'][0]['html'])->toContain('<h2>Old</h2>')
        ->and($data['blocks'][1]['html'])->toBe('<p>kept</p>')
        ->and($data['blocks'][2])->toBe(['type' => 'thinking', 'text' => 'hm']);
});

it('tags an agent line with its agent and leaves the lines of Claude itself untagged', function () {
    $projector = new ThreadEventProjector;
    $assistant = ['type' => 'assistant', 'message' => ['id' => 'm1', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'Bash', 'input' => ['command' => 'ls']]]]];
    $prompt = ['type' => 'user', 'uuid' => 'u-1', 'message' => ['content' => 'Run ls']];
    $result = ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => 'ok']]]];

    expect($projector->project($assistant)[0]['data'])->not->toHaveKey('agentId')
        ->and($projector->project([...$assistant, 'agent_id' => 'a1', 'parent_tool_use_id' => 'toolu_parent'])[0]['data']['agentId'])->toBe('a1')
        ->and($projector->project([...$prompt, 'agent_id' => 'a1', 'parent_tool_use_id' => 'toolu_parent'])[0]['data'])->toMatchArray(['role' => 'user', 'agentId' => 'a1'])
        ->and($projector->project([...$result, 'agent_id' => 'a1'])[0]['data']['agentId'])->toBe('a1')
        ->and($projector->project([...$assistant, 'parent_tool_use_id' => 'toolu_parent'])[0]['data']['agentId'])->toBe('toolu_parent')
        ->and($projector->project(['type' => 'result', 'subtype' => 'success', 'agent_id' => 'a1'])[0]['data'])->not->toHaveKey('agentId');
});

it('shows a ci_diagnosis block as readable text and hides the CI failure outcome line', function () {
    $text = "Waiting on your answer.\n\n```ci_diagnosis\n{\"why\": \"Two npm advisories fail the audit.\", \"next\": \"Approve a lockfile bump.\"}\n```\n\nCI-FAILURE-OUTCOME: fixed";
    $projector = new ThreadEventProjector;

    $assistant = $projector->project(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => $text]]]])[0]['data']['blocks'][0];
    $result = $projector->project(['type' => 'result', 'result' => $text])[0]['data'];

    foreach ([$assistant, $result] as $entry) {
        expect($entry['text'])->toBe("Waiting on your answer.\n\n**Why the check fails:** Two npm advisories fail the audit.\n\n**What to do:** Approve a lockfile bump.")
            ->and($entry['html'])->toContain('<strong>Why the check fails:</strong>')
            ->not->toContain('ci_diagnosis', 'CI-FAILURE-OUTCOME');
    }
});

it('leaves text without a CI failure outcome line untouched, trailing whitespace included', function () {
    $text = "Checking the upload queue. \n";

    expect((new ThreadEventProjector)->project(['type' => 'result', 'result' => $text])[0]['data']['text'])->toBe($text);
});

it('leaves a ci_diagnosis block that is not valid json as it is', function () {
    $text = "```ci_diagnosis\nnot json\n```";

    expect((new ThreadEventProjector)->project(['type' => 'result', 'result' => $text])[0]['data']['text'])->toBe($text);
});

it('re-renders stored assistant entries whose html still holds a ci_diagnosis block or outcome line', function () {
    $data = (new ThreadEventProjector)->withHtml(['role' => 'assistant', 'blocks' => [
        ['type' => 'text', 'text' => "Done.\n\nCI-FAILURE-OUTCOME: fixed", 'html' => "<p>Done.</p>\n<p>CI-FAILURE-OUTCOME: fixed</p>\n"],
    ]]);

    expect($data['blocks'][0]['html'])->toBe("<p>Done.</p>\n");
});

it('splits a follow-up summary into changes, replies and the PR description', function () {
    $text = <<<'MD'
    ## What changed in this run

    - **New log kind:** added `prompted_draft`.
      Drafts log under it.
    - **Tests:** one new test.

    ## Replies

    - [c:4766923880] Fixed in e16a046b.

    ## PR description

    ## Summary

    Agents can draft from their own words.
    MD;

    $block = (new ThreadEventProjector)->withHtml(['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => $text, 'html' => '<p>stored</p>']]])['blocks'][0];

    expect($block['summary']['changes'])->toHaveCount(2)
        ->and($block['summary']['changes'][0])->toContain('<strong>New log kind:</strong>', 'Drafts log under it.')
        ->and($block['summary']['introHtml'])->toBe('')
        ->and($block['summary']['replies'])->toHaveCount(1)
        ->and($block['summary']['replies'][0]['commentId'])->toBe(4766923880)
        ->and($block['summary']['replies'][0]['html'])->toContain('Fixed in e16a046b.')->not->toContain('[c:')
        ->and($block['summary']['descriptionHtml'])->toContain('Agents can draft from their own words.');
});

it('gives other text no summary', function () {
    $block = (new ThreadEventProjector)->withHtml(['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => "## Notes\n\n- one"]]])['blocks'][0];

    expect($block)->not->toHaveKey('summary');
});

it('removes internal lines from a reply when it is read', function () {
    $text = "Done.\n\nVisual capture: done (real flow)\n\n🤖 Generated with [Claude Code](https://claude.com/claude-code)\n\nCo-Authored-By: Claude <noreply@anthropic.com>\nhttps://claude.ai/code/session_01ABC\n";
    $projector = new ThreadEventProjector;

    $result = $projector->project(['type' => 'result', 'result' => $text])[0]['data'];
    $assistant = $projector->project(['type' => 'assistant', 'message' => ['id' => 'm1', 'content' => [['type' => 'text', 'text' => $text]]]])[0]['data']['blocks'][0];

    expect($result['text'])->toBe('Done.')
        ->and($result['html'])->not->toContain('Visual capture')
        ->and($assistant['text'])->toBe('Done.');
});

it('removes internal lines from html that was stored before', function () {
    $block = ['type' => 'text', 'text' => "Done.\nVisual capture: skipped", 'html' => "<p>Done.\nVisual capture: skipped</p>\n"];

    $data = (new ThreadEventProjector)->withHtml(['role' => 'assistant', 'blocks' => [$block]]);

    expect($data['blocks'][0]['html'])->not->toContain('Visual capture');
});

it('splits the closing summary of work without a pull request, and keeps every section', function () {
    $text = <<<'MD'
    Both parts are done.

    ## Summary

    Guests reach the sign-up page.

    ## What to check

    - **Merge order.** Website first,
      then docs.
    - **Login.** Unchanged.

    ## Verified

    Ran the tests.

    ## Changes

    ### Website
    - **Redirect.** Added.
    MD;

    $block = (new ThreadEventProjector)->withHtml(['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => $text, 'html' => '<p>stored</p>']]])['blocks'][0];

    expect($block)->not->toHaveKey('summary')
        ->and($block['workSummary']['summaryHtml'])->toContain('Both parts are done.', 'Guests reach the sign-up page.')
        ->and($block['workSummary']['checks'])->toHaveCount(2)
        ->and($block['workSummary']['checks'][0])->toContain('<strong>Merge order.</strong>', 'then docs.')
        ->and($block['workSummary']['restHtml'])->toContain('Verified', 'Ran the tests.', 'Website', 'Added.')->not->toContain('What to check');
});

it('keeps plain replies and the summary of a follow-up run out of the work summary', function (string $text) {
    $block = (new ThreadEventProjector)->withHtml(['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => $text]]])['blocks'][0];

    expect($block)->not->toHaveKey('workSummary');
})->with([
    'a reply with one heading' => "## Summary\n\nIt is blue.",
    'a follow-up run that rewrote the description' => "## What changed in this run\n\n- One\n\n## PR description\n\n## Summary\n\nNew.\n\n## Verified\n\nTests.",
]);

it('projects the compacting state and the compaction boundary, and leaves out an agent\'s own compaction', function () {
    $projector = new ThreadEventProjector;

    expect($projector->project(['type' => 'system', 'subtype' => 'status', 'status' => 'compacting'])[0]['data'])->toBe(['role' => 'system', 'subtype' => 'compacting'])
        ->and($projector->project(['type' => 'system', 'subtype' => 'status', 'status' => null]))->toBe([])
        ->and($projector->project(['type' => 'system', 'subtype' => 'compact_boundary', 'compact_metadata' => ['trigger' => 'auto', 'pre_tokens' => 412000, 'post_tokens' => 38000, 'duration_ms' => 21000]])[0]['data'])
        ->toBe(['role' => 'system', 'subtype' => 'compact_boundary', 'trigger' => 'auto', 'preTokens' => 412000, 'postTokens' => 38000, 'durationMs' => 21000])
        ->and($projector->project(['type' => 'system', 'subtype' => 'compact_boundary', 'agent_id' => 'a1', 'compact_metadata' => ['trigger' => 'auto']]))->toBe([]);
});
