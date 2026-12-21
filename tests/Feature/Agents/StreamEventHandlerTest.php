<?php

use App\Agents\StreamEventHandler;
use App\Models\TaskLog;
use App\Models\YakTask;

beforeEach(function () {
    $this->task = YakTask::factory()->running()->create();
    $this->handler = new StreamEventHandler($this->task);
});

test('handles assistant text events', function () {
    $this->handler->handle([
        'type' => 'assistant',
        'message' => [
            'content' => [
                ['type' => 'text', 'text' => 'I will read the README first.'],
            ],
        ],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log)->not->toBeNull();
    expect($log->message)->toBe('I will read the README first.');
    expect($log->metadata['type'])->toBe('assistant');
});

test('handles bash tool use events', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Bash',
        'input' => [
            'command' => 'npm install',
            'description' => 'Install dependencies',
        ],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('⚡ Install dependencies');
    expect($log->metadata['type'])->toBe('tool_use');
    expect($log->metadata['tool'])->toBe('Bash');
});

test('handles bash tool use with command when no description', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Bash',
        'input' => ['command' => 'ls -la'],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('⚡ `ls -la`');
});

test('handles read tool use', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Read',
        'input' => ['file_path' => '/app/README.md'],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('📄 Reading `/app/README.md`');
});

test('handles edit tool use', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Edit',
        'input' => ['file_path' => '/app/config.php'],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('✏️ Editing `/app/config.php`');
});

test('handles grep tool use', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Grep',
        'input' => ['pattern' => 'TODO'],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('🔍 Searching for `TODO`');
});

test('handles tool result and updates pending log', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Bash',
        'input' => ['command' => 'echo hello'],
    ]);

    $this->handler->handle([
        'type' => 'tool_result',
        'content' => 'hello',
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toContain('→ exit 0');
    expect($log->metadata['output'])->toBe('hello');
    expect($log->metadata['is_error'])->toBeFalse();
});

test('handles tool result with error', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Bash',
        'input' => ['command' => 'false'],
    ]);

    $this->handler->handle([
        'type' => 'tool_result',
        'content' => 'Exit code 1',
        'is_error' => true,
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toContain('→ exit 1');
    expect($log->level)->toBe('warning');
    expect($log->metadata['is_error'])->toBeTrue();
});

test('handles result event', function () {
    $resultEvent = [
        'type' => 'result',
        'session_id' => 'abc123',
        'result' => 'All done',
        'is_error' => false,
        'cost_usd' => 0.15,
        'num_turns' => 5,
        'duration_ms' => 30000,
    ];

    $this->handler->handle($resultEvent);

    expect($this->handler->getResultEvent())->toBe($resultEvent);
});

test('previews long assistant messages and keeps the full text in metadata', function () {
    $longText = str_repeat('a', 600);

    $this->handler->handle([
        'type' => 'assistant',
        'message' => [
            'content' => [
                ['type' => 'text', 'text' => $longText],
            ],
        ],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect(mb_strlen($log->message))->toBeLessThan(510);
    expect($log->message)->toEndWith('…');
    expect($log->metadata['text'])->toBe($longText);
});

test('truncates long bash output', function () {
    $lines = [];
    for ($i = 0; $i < 50; $i++) {
        $lines[] = "line {$i}";
    }
    $output = implode("\n", $lines);

    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Bash',
        'input' => ['command' => 'big-output'],
    ]);

    $this->handler->handle([
        'type' => 'tool_result',
        'content' => $output,
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->metadata['output'])->toContain('lines hidden');
    expect($log->metadata['output_lines'])->toBe(50);
});

test('ignores empty assistant messages', function () {
    $this->handler->handle([
        'type' => 'assistant',
        'message' => [
            'content' => [
                ['type' => 'text', 'text' => ''],
            ],
        ],
    ]);

    expect(TaskLog::where('yak_task_id', $this->task->id)->count())->toBe(0);
});

test('ignores unknown event types', function () {
    $this->handler->handle([
        'type' => 'system',
        'subtype' => 'init',
    ]);

    expect(TaskLog::where('yak_task_id', $this->task->id)->count())->toBe(0);
});

test('handles mcp tool calls', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'mcp__context7__query-docs',
        'input' => ['query' => 'livewire'],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('🔌 context7: query-docs(query: "livewire")');
    expect($log->metadata['tool'])->toBe('mcp__context7__query-docs');
});

test('formats TodoWrite with in-progress activeForm', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'TodoWrite',
        'input' => [
            'todos' => [
                ['content' => 'Read file', 'status' => 'completed', 'activeForm' => 'Reading file'],
                ['content' => 'Run syntax check', 'status' => 'in_progress', 'activeForm' => 'Running syntax check'],
                ['content' => 'Commit', 'status' => 'pending', 'activeForm' => 'Committing'],
            ],
        ],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('✅ Running syntax check');
});

test('formats TodoWrite with all completed falls back to count', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'TodoWrite',
        'input' => [
            'todos' => [
                ['content' => 'Read', 'status' => 'completed', 'activeForm' => 'Reading'],
                ['content' => 'Edit', 'status' => 'completed', 'activeForm' => 'Editing'],
            ],
        ],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('✅ Updated 2 todos');
});

test('formats TodoWrite with single todo uses singular', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'TodoWrite',
        'input' => [
            'todos' => [
                ['content' => 'Read', 'status' => 'completed', 'activeForm' => 'Reading'],
            ],
        ],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('✅ Updated 1 todo');
});

test('formats ToolSearch with query', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'ToolSearch',
        'input' => ['query' => 'select:mcp__linear__search_issues'],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('🔎 Tool search: select:mcp__linear__search_issues');
});

test('formats WebFetch with url', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'WebFetch',
        'input' => ['url' => 'https://example.com'],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('🌐 Fetching https://example.com');
});

test('formats WebSearch with query', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'WebSearch',
        'input' => ['query' => 'laravel 13 features'],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('🔎 Web search: laravel 13 features');
});

test('formats NotebookEdit with notebook_path', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'NotebookEdit',
        'input' => ['notebook_path' => '/nb/analysis.ipynb'],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('✏️ Editing notebook `/nb/analysis.ipynb`');
});

test('formats mcp call with two priority params', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'mcp__linear__search_issues',
        'input' => ['query' => 'Retry failed upload requests', 'limit' => 1],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('🔌 linear: search_issues(query: "Retry failed upload requests", limit: 1)');
});

test('formats mcp call prefers body over other params', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'mcp__linear__add_comment',
        'input' => [
            'issueId' => '85deb9ad-8352-4a02-944d-62d935f58628',
            'body' => str_repeat('x', 100),
        ],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    // body is priority-picked first and truncated to 60 chars; issueId follows
    expect($log->message)->toContain('body: "' . str_repeat('x', 60) . '…"');
    expect($log->message)->toContain('issueId: "85deb9ad-8352-4a02-944d-62d935f58628"');
});

test('formats mcp call without scalar params drops parens', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'mcp__playwright__browser_snapshot',
        'input' => [],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('🔌 playwright: browser_snapshot');
});

test('strips claude_ai_ prefix from mcp server name', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'mcp__claude_ai_Notion__notion-search',
        'input' => ['query' => 'meeting notes'],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('🔌 notion: notion-search(query: "meeting notes")');
});

test('mcp call collapses whitespace in string params', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'mcp__linear__add_comment',
        'input' => ['body' => "line one\n\nline two\twith tabs"],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('🔌 linear: add_comment(body: "line one line two with tabs")');
});

test('extracts tool_use blocks from assistant messages', function () {
    $this->handler->handle([
        'type' => 'assistant',
        'message' => [
            'content' => [
                [
                    'type' => 'tool_use',
                    'name' => 'Glob',
                    'input' => ['pattern' => 'src/**'],
                    'id' => 'toolu_abc123',
                ],
            ],
        ],
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log)->not->toBeNull();
    expect($log->message)->toBe('📂 Finding files: `src/**`');
    expect($log->metadata['type'])->toBe('tool_use');
    expect($log->metadata['tool'])->toBe('Glob');
});

test('extracts tool_use alongside text from assistant messages', function () {
    $this->handler->handle([
        'type' => 'assistant',
        'message' => [
            'content' => [
                ['type' => 'text', 'text' => 'Let me check the files.'],
                [
                    'type' => 'tool_use',
                    'name' => 'Read',
                    'input' => ['file_path' => '/app/config.php'],
                    'id' => 'toolu_def456',
                ],
            ],
        ],
    ]);

    $logs = TaskLog::where('yak_task_id', $this->task->id)->orderBy('id')->get();
    expect($logs)->toHaveCount(2);
    expect($logs[0]->metadata['type'])->toBe('assistant');
    expect($logs[0]->message)->toBe('Let me check the files.');
    expect($logs[1]->metadata['type'])->toBe('tool_use');
    expect($logs[1]->metadata['tool'])->toBe('Read');
});

test('a thinking block is logged as a flagged assistant row before the message text', function () {
    $this->handler->handle([
        'type' => 'assistant',
        'message' => [
            'content' => [
                ['type' => 'thinking', 'thinking' => 'The base image has no gd extension.'],
                ['type' => 'text', 'text' => 'Installing gd.'],
            ],
        ],
    ]);

    $logs = TaskLog::where('yak_task_id', $this->task->id)->orderBy('id')->get();
    expect($logs)->toHaveCount(2);
    expect($logs[0]->metadata)->toMatchArray(['type' => 'assistant', 'thinking' => true]);
    expect($logs[0]->message)->toBe('The base image has no gd extension.');
    expect($logs[1]->metadata)->not->toHaveKey('thinking');
});

test('a failed Bash result stores its exit code', function () {
    $this->handler->handle([
        'type' => 'assistant',
        'message' => ['content' => [['type' => 'tool_use', 'name' => 'Bash', 'input' => ['command' => 'false'], 'id' => 'toolu_exit']]],
    ]);
    $this->handler->handle([
        'type' => 'user',
        'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_exit', 'content' => 'Exit code 2', 'is_error' => true]]],
    ]);

    expect(TaskLog::where('yak_task_id', $this->task->id)->first()->metadata)->toMatchArray(['is_error' => true, 'exit_code' => 2]);
});

test('tool_result works after tool_use extracted from assistant message', function () {
    $this->handler->handle([
        'type' => 'assistant',
        'message' => [
            'content' => [
                [
                    'type' => 'tool_use',
                    'name' => 'Bash',
                    'input' => ['command' => 'echo hello', 'description' => 'Say hello'],
                    'id' => 'toolu_ghi789',
                ],
            ],
        ],
    ]);

    $this->handler->handle([
        'type' => 'tool_result',
        'content' => 'hello',
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toContain('→ exit 0');
    expect($log->metadata['output'])->toBe('hello');
});

test('heartbeat touches the task and appends elapsed-duration suffix to the pending tool log', function () {
    $before = $this->task->fresh()->updated_at;

    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Bash',
        'input' => ['command' => 'docker build .', 'description' => 'Build image'],
    ]);

    $this->travel(5)->minutes();
    $this->handler->heartbeat(125);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('⚡ Build image (2m)');
    expect($this->task->fresh()->updated_at->greaterThan($before))->toBeTrue();
});

test('repeated heartbeats rewrite the duration suffix instead of stacking it', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Bash',
        'input' => ['command' => 'docker build .', 'description' => 'Build image'],
    ]);

    $this->handler->heartbeat(60);
    $this->handler->heartbeat(180);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('⚡ Build image (3m)');
});

test('tool_result strips the heartbeat suffix so the final message reads "→ exit N"', function () {
    $this->handler->handle([
        'type' => 'tool_use',
        'tool' => 'Bash',
        'input' => ['command' => 'docker build .', 'description' => 'Build image'],
        'id' => 'toolu_heartbeat',
    ]);
    $this->handler->heartbeat(240);

    $this->handler->handle([
        'type' => 'tool_result',
        'tool_use_id' => 'toolu_heartbeat',
        'content' => 'Successfully tagged image:latest',
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->first();
    expect($log->message)->toBe('⚡ Build image → exit 0');
});

test('heartbeat is a no-op when no tool is pending but still touches the task', function () {
    $before = $this->task->fresh()->updated_at;

    $this->travel(5)->minutes();
    $this->handler->heartbeat(30);

    expect(TaskLog::where('yak_task_id', $this->task->id)->count())->toBe(0);
    expect($this->task->fresh()->updated_at->greaterThan($before))->toBeTrue();
});

test('captures the session id from the first event that carries one', function () {
    expect($this->handler->getSessionId())->toBeNull();

    $this->handler->handle([
        'type' => 'system',
        'subtype' => 'init',
        'session_id' => 'sess_from_init',
    ]);

    $this->handler->handle([
        'type' => 'assistant',
        'session_id' => 'sess_from_init',
        'message' => ['content' => [['type' => 'text', 'text' => 'hello']]],
    ]);

    expect($this->handler->getSessionId())->toBe('sess_from_init');
});

test('keeps the full text of the most recent assistant message', function () {
    $longText = str_repeat('x', 800);

    $this->handler->handle([
        'type' => 'assistant',
        'message' => ['content' => [['type' => 'text', 'text' => 'first']]],
    ]);
    $this->handler->handle([
        'type' => 'assistant',
        'message' => ['content' => [['type' => 'text', 'text' => $longText]]],
    ]);

    // The task log truncates at 500 chars; the handler keeps the whole message.
    expect($this->handler->getLastAssistantText())->toBe($longText);
});

test('logs a runner error with secrets redacted and only its first line', function () {
    $this->handler->handle([
        'type' => 'runner',
        'event' => 'error',
        'error' => "Error: Claude Code process exited with code 1 for sk-ant-api03-abcdefghijklmnopqrstuvwxyz\n    at ChildProcess.<anonymous> (file:///opt/yak-runner/sdk.mjs:1:1)",
    ]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->firstOrFail();
    expect($log->level)->toBe('error')
        ->and($log->message)->toStartWith('Agent runner error: Error: Claude Code process exited with code 1')
        ->and($log->message)->not->toContain('sk-ant-api03-abcdef')
        ->and($log->message)->not->toContain('ChildProcess');
});

test('logs the commands the runner swept after the final answer', function () {
    $this->handler->handle(['type' => 'runner', 'event' => 'swept', 'pids' => [900, 901], 'commands' => ['node playwright run-server', 'tail -8']]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->firstOrFail();
    expect($log->level)->toBe('info')
        ->and($log->message)->toBe('Stopped leftover processes after the final answer: node playwright run-server, tail -8');
});

test('logs a session that runs without auto mode', function () {
    $this->handler->handle(['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => 'default', 'reason' => 'session_mode']);
    $this->handler->handle(['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => null, 'reason' => 'repository_settings', 'file' => '/workspace/.claude/settings.json', 'setting' => 'disableAutoMode', 'blocked' => true]);

    expect(TaskLog::where('yak_task_id', $this->task->id)->orderBy('id')->pluck('message')->all())->toBe([
        'Auto mode is off for this session: the session runs in default mode.',
        'The turn stopped: the repository settings turn it off (.claude/settings.json: disableAutoMode).',
    ]);
});

test('logs the shell commands the runner stopped after the final answer', function () {
    $this->handler->handle(['type' => 'runner', 'event' => 'shells_stopped', 'tasks' => [['taskId' => 'b1', 'description' => 'Seed the demo thread']]]);

    $log = TaskLog::where('yak_task_id', $this->task->id)->firstOrFail();
    expect($log->level)->toBe('info')
        ->and($log->message)->toBe('Stopped commands left running after the final answer: Seed the demo thread');
});

test('ignores runner events that are not errors', function () {
    $this->handler->handle(['type' => 'runner', 'event' => 'started', 'pid' => 12]);

    expect(TaskLog::where('yak_task_id', $this->task->id)->count())->toBe(0);
});
