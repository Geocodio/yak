<?php

use App\Agents\StreamEventHandler;
use App\Models\TaskLog;
use App\Models\YakTask;

beforeEach(function () {
    $this->task = YakTask::factory()->running()->create();
    $this->handler = new StreamEventHandler($this->task);
    $this->logs = fn () => TaskLog::where('yak_task_id', $this->task->id)->orderBy('id')->get();
    $this->say = fn (array ...$blocks) => $this->handler->handle(['type' => 'assistant', 'message' => ['content' => $blocks]]);
    $this->call = fn (string $tool, array $input, ?string $id = null) => ($this->say)(['type' => 'tool_use', 'name' => $tool, 'input' => $input, 'id' => $id]);
    // The CLI nests each result in a user message and sends no top-level tool_result.
    $this->answer = fn (string $id, string|array $content, bool $isError = false) => $this->handler->handle(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $content, 'is_error' => $isError]]]]);
});

it('logs one readable line for each tool call', function () {
    $calls = [
        ['Bash', ['command' => 'npm install', 'description' => 'Install dependencies'], '⚡ Install dependencies'],
        ['Bash', ['command' => 'ls -la'], '⚡ `ls -la`'],
        ['Bash', ['command' => str_repeat('c', 130)], '⚡ `' . str_repeat('c', 120) . '…`'],
        ['Read', ['file_path' => '/app/README.md'], '📄 Reading `/app/README.md`'],
        ['Edit', ['file_path' => '/app/config.php'], '✏️ Editing `/app/config.php`'],
        ['Write', ['file_path' => '/app/new.php'], '📝 Writing `/app/new.php`'],
        ['Grep', ['pattern' => 'TODO'], '🔍 Searching for `TODO`'],
        ['Glob', ['pattern' => 'src/**'], '📂 Finding files: `src/**`'],
        ['Agent', ['description' => 'review the diff'], '🤖 Spawning agent: review the diff'],
        ['ToolSearch', ['query' => 'select:mcp__linear__search_issues'], '🔎 Tool search: select:mcp__linear__search_issues'],
        ['WebFetch', ['url' => 'https://example.com'], '🌐 Fetching https://example.com'],
        ['WebSearch', ['query' => 'laravel 13 features'], '🔎 Web search: laravel 13 features'],
        ['NotebookEdit', ['notebook_path' => '/nb/analysis.ipynb'], '✏️ Editing notebook `/nb/analysis.ipynb`'],
        ['SomethingNew', [], '🔧 SomethingNew'],
        ['TodoWrite', ['todos' => [['status' => 'completed', 'activeForm' => 'Reading'], ['status' => 'in_progress', 'activeForm' => 'Running syntax check'], ['status' => 'pending', 'activeForm' => 'Committing']]], '✅ Running syntax check'],
        ['TodoWrite', ['todos' => [['status' => 'completed'], ['status' => 'completed']]], '✅ Updated 2 todos'],
        ['TodoWrite', ['todos' => [['status' => 'completed']]], '✅ Updated 1 todo'],
        ['mcp__context7__query-docs', ['query' => 'livewire'], '🔌 context7: query-docs(query: "livewire")'],
        ['mcp__linear__search_issues', ['query' => 'Retry failed upload requests', 'limit' => 1], '🔌 linear: search_issues(query: "Retry failed upload requests", limit: 1)'],
        // body is picked before the other params and cut to 60 characters
        ['mcp__linear__add_comment', ['issueId' => '85deb9ad-8352-4a02-944d-62d935f58628', 'body' => str_repeat('x', 100)], '🔌 linear: add_comment(body: "' . str_repeat('x', 60) . '…", issueId: "85deb9ad-8352-4a02-944d-62d935f58628")'],
        ['mcp__linear__add_comment', ['body' => "line one\n\nline two\twith tabs"], '🔌 linear: add_comment(body: "line one line two with tabs")'],
        ['mcp__playwright__browser_snapshot', [], '🔌 playwright: browser_snapshot'],
        ['mcp__claude_ai_Notion__notion-search', ['query' => 'meeting notes'], '🔌 notion: notion-search(query: "meeting notes")'],
    ];

    foreach ($calls as [$tool, $input]) {
        ($this->call)($tool, $input);
    }

    $logs = ($this->logs)();

    expect($logs->pluck('message')->all())->toBe(array_column($calls, 2))
        ->and($logs->pluck('metadata.tool')->all())->toBe(array_column($calls, 0))
        ->and($logs->pluck('metadata.type')->unique()->all())->toBe(['tool_use']);
});

it('cuts the file contents of a write or an edit before storing the input', function () {
    $long = str_repeat('f', 300);

    ($this->call)('Edit', ['old_string' => $long, 'new_string' => $long]);
    ($this->call)('Write', ['content' => $long]);

    $cut = str_repeat('f', 200) . '… (truncated)';
    expect(($this->logs)()->pluck('metadata.input')->all())->toBe([['old_string' => $cut, 'new_string' => $cut], ['content' => $cut]]);
});

it('logs thinking first, then the text, then the tool calls of one message', function () {
    ($this->say)(
        ['type' => 'thinking', 'thinking' => 'The base image has no gd extension.'],
        ['type' => 'text', 'text' => 'Installing gd.'],
        ['type' => 'tool_use', 'name' => 'Read', 'input' => ['file_path' => '/app/config.php'], 'id' => 'toolu_1'],
    );

    $logs = ($this->logs)();

    expect($logs->pluck('message')->all())->toBe(['The base image has no gd extension.', 'Installing gd.', '📄 Reading `/app/config.php`'])
        ->and($logs->pluck('metadata.type')->all())->toBe(['assistant', 'assistant', 'tool_use'])
        ->and($logs[0]->metadata['thinking'])->toBeTrue()
        ->and($logs[1]->metadata)->not->toHaveKey('thinking');
});

it('previews a long assistant message and keeps the full text', function () {
    $long = str_repeat('a', 600);

    ($this->say)(['type' => 'text', 'text' => 'first']);
    ($this->say)(['type' => 'text', 'text' => $long]);

    $log = ($this->logs)()->last();

    expect($log->message)->toBe(str_repeat('a', 500) . '…')
        ->and($log->metadata['text'])->toBe($long)
        ->and($this->handler->getLastAssistantText())->toBe($long);
});

it('logs nothing for an event with nothing to say', function (array $event) {
    $this->handler->handle($event);

    expect(($this->logs)())->toBeEmpty();
})->with([
    'empty assistant text' => [['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => '']]]]],
    'system init' => [['type' => 'system', 'subtype' => 'init']],
    'runner event that is not an error' => [['type' => 'runner', 'event' => 'started', 'pid' => 12]],
]);

it('attaches each result to its own call, in any order', function () {
    ($this->call)('Bash', ['command' => 'git log --oneline -1'], 'toolu_a');
    ($this->call)('Bash', ['command' => 'ls'], 'toolu_b');
    ($this->call)('Bash', ['command' => 'false'], 'toolu_c');

    ($this->answer)('toolu_c', 'Exit code 2', true);
    ($this->answer)('toolu_b', [['type' => 'text', 'text' => 'README.md'], ['type' => 'text', 'text' => 'composer.json']]);
    ($this->answer)('toolu_a', '179c023aa Explain duplicate spam entries');

    [$first, $second, $third] = ($this->logs)()->all();

    expect($first->metadata)->toMatchArray(['output' => '179c023aa Explain duplicate spam entries', 'is_error' => false, 'exit_code' => 0])
        ->and($first->message)->toBe('⚡ `git log --oneline -1` → exit 0')
        ->and($first->level)->toBe('info')
        ->and($first->metadata['duration_ms'])->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($second->metadata['output'])->toBe("README.md\ncomposer.json")
        ->and($third->metadata)->toMatchArray(['is_error' => true, 'exit_code' => 2])
        ->and($third->message)->toBe('⚡ `false` → exit 2')
        ->and($third->level)->toBe('warning');
});

it('gives a result without an id to the latest call, and reads it as a success unless it says otherwise', function (array $result, string $suffix, string $level) {
    // A tool call and its result can also come as events of their own.
    $this->handler->handle(['type' => 'tool_use', 'tool' => 'Bash', 'input' => ['command' => 'false']]);
    $this->handler->handle(['type' => 'tool_result', 'content' => 'done', ...$result]);

    $log = ($this->logs)()->sole();

    expect($log->message)->toBe("⚡ `false` {$suffix}")
        ->and($log->metadata['output'])->toBe('done')
        ->and($log->level)->toBe($level);
})->with([
    'no is_error' => [[], '→ exit 0', 'info'],
    'an error' => [['is_error' => true], '→ exit 1', 'warning'],
]);

it('keeps only the head and the tail of long output', function () {
    ($this->call)('Bash', ['command' => 'big-output'], 'toolu_a');
    ($this->answer)('toolu_a', implode("\n", range(1, 50)));

    expect(($this->logs)()->sole()->metadata)->toMatchArray(['output' => "1\n2\n3\n4\n5\n\n… (40 lines hidden) …\n\n46\n47\n48\n49\n50", 'output_lines' => 50]);
});

it('shows the elapsed time on the running call once, and drops it when the result comes', function () {
    $before = $this->task->fresh()->updated_at;
    ($this->call)('Bash', ['command' => 'docker build .', 'description' => 'Build image'], 'toolu_a');

    $this->travel(5)->minutes();
    $this->handler->heartbeat(45);

    expect(($this->logs)()->sole()->message)->toBe('⚡ Build image (45s)')
        ->and($this->task->fresh()->updated_at->greaterThan($before))->toBeTrue();

    $this->handler->heartbeat(120);

    expect(($this->logs)()->sole()->message)->toBe('⚡ Build image (2m)');

    ($this->answer)('toolu_a', 'Successfully tagged image:latest');
    $this->handler->heartbeat(300);

    expect(($this->logs)()->sole()->message)->toBe('⚡ Build image → exit 0');
});

it('touches the task on a heartbeat also when no call is running', function () {
    $before = $this->task->fresh()->updated_at;

    $this->travel(5)->minutes();
    $this->handler->heartbeat(30);

    expect(($this->logs)())->toBeEmpty()
        ->and($this->task->fresh()->updated_at->greaterThan($before))->toBeTrue();
});

it('keeps the first session id and the result event', function () {
    expect($this->handler->getSessionId())->toBeNull();
    $result = ['type' => 'result', 'session_id' => 'sess_later', 'result' => 'All done', 'is_error' => false, 'num_turns' => 5];

    $this->handler->handle(['type' => 'system', 'subtype' => 'init', 'session_id' => 'sess_from_init']);
    $this->handler->handle($result);

    expect($this->handler->getSessionId())->toBe('sess_from_init')
        ->and($this->handler->getResultEvent())->toBe($result);
});

it('logs a runner error with secrets redacted and only its first line', function () {
    $event = ['type' => 'runner', 'event' => 'error', 'error' => "Error: Claude Code process exited with code 1 for sk-ant-api03-abcdefghijklmnopqrstuvwxyz\n    at ChildProcess.<anonymous> (file:///opt/yak-runner/sdk.mjs:1:1)"];

    $this->handler->handle($event);

    $log = ($this->logs)()->sole();

    // The failure message of a run takes this text without the logger, so it redacts on its own.
    expect(StreamEventHandler::runnerError($event))->not->toContain('sk-ant-api03-abcdef')
        ->and($log->level)->toBe('error')
        ->and($log->message)->toStartWith('Agent runner error: Error: Claude Code process exited with code 1')
        ->not->toContain('sk-ant-api03-abcdef')
        ->not->toContain('ChildProcess');
});

it('logs what the runner stopped and why auto mode is off', function () {
    $this->handler->handle(['type' => 'runner', 'event' => 'swept', 'pids' => [900, 901], 'commands' => ['node playwright run-server', 'tail -8']]);
    $this->handler->handle(['type' => 'runner', 'event' => 'shells_stopped', 'tasks' => [['taskId' => 'b1', 'description' => 'Seed the demo thread']]]);
    $this->handler->handle(['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => 'default', 'reason' => 'session_mode']);
    $this->handler->handle(['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => null, 'reason' => 'repository_settings', 'file' => '/workspace/.claude/settings.json', 'setting' => 'disableAutoMode', 'blocked' => true]);

    expect(($this->logs)()->map(fn (TaskLog $log): array => [$log->level, $log->message])->all())->toBe([
        ['info', 'Stopped leftover processes after the final answer: node playwright run-server, tail -8'],
        ['info', 'Stopped commands left running after the final answer: Seed the demo thread'],
        ['warning', 'Auto mode is off for this session: the session runs in default mode.'],
        ['warning', 'The turn stopped: the repository settings turn it off (.claude/settings.json: disableAutoMode).'],
    ]);
});
