<?php

namespace App\Agents;

use App\DataTransferObjects\RunStats;
use App\Models\TaskLog;
use App\Models\YakTask;
use App\Services\TaskLogger;
use App\Services\Threads\SandboxMemory;
use App\Support\SecretRedactor;

class StreamEventHandler
{
    private ?TaskLog $pendingToolLog = null;

    private ?string $pendingToolName = null;

    /**
     * Original message for the in-flight tool log, captured the first
     * time heartbeat() appends a duration suffix so repeated heartbeats
     * rewrite rather than accumulate "(1m) (2m) (3m)".
     */
    private ?string $pendingToolBaseMessage = null;

    /** @var array<string, mixed>|null */
    private ?array $resultEvent = null;

    /**
     * `result` events seen. More than one when a steered message reached
     * the CLI after a turn ended, so it ran another turn.
     */
    private int $resultCount = 0;

    /**
     * Messages from stdin the CLI echoed back (`--replay-user-messages`),
     * which it does at the moment it takes each one into the conversation.
     */
    private int $replayedMessageCount = 0;

    /**
     * Session id from the first stream event that carries one (the
     * `system.init` event, normally). Captured early so the runner can
     * `--resume` the session when the CLI exits before the `result` event.
     */
    private ?string $sessionId = null;

    /**
     * Full text of the most recent assistant message, untruncated. Used to
     * synthesize a result when the stream ends without a `result` event.
     */
    private string $lastAssistantText = '';

    /**
     * In-flight tool calls keyed by tool_use_id, so a result attaches to
     * the call it belongs to rather than to whichever call happened to be
     * most recent.
     *
     * @var array<string, array{log: TaskLog, tool: string, started: float}>
     */
    private array $pendingTools = [];

    public function __construct(
        private readonly YakTask $task,
        private readonly RunStats $stats = new RunStats,
    ) {}

    /**
     * Counters accumulated from the stream so far (tool calls, retries,
     * per-model usage). Shared with the runner that owns the stream.
     */
    public function getStats(): RunStats
    {
        return $this->stats;
    }

    /**
     * Called from the stream loop when Claude has been silent for a
     * while but the exec process is still alive (typically during long
     * `Bash` calls like `docker build`). Two jobs:
     *
     *   1. Touch the task so `yak:reap-orphaned-tasks` doesn't consider
     *      it orphaned — its SQL filter is `updated_at < threshold`, so
     *      a heartbeat keeps it out of the candidate set.
     *   2. Update the in-flight tool_use log's message with an elapsed
     *      duration so the task detail UI reflects that work is still
     *      happening. No new log rows are created.
     */
    public function heartbeat(int $idleSeconds): void
    {
        $this->task->touch();

        if ($this->pendingToolLog === null) {
            return;
        }

        if ($this->pendingToolBaseMessage === null) {
            $this->pendingToolBaseMessage = $this->pendingToolLog->message;
        }

        $this->pendingToolLog->update([
            'message' => $this->pendingToolBaseMessage . ' ' . $this->formatElapsed($idleSeconds),
        ]);
    }

    /**
     * Process a single line of stream-json output.
     *
     * @param  array<string, mixed>  $event
     */
    public function handle(array $event): void
    {
        $type = $event['type'] ?? '';

        $sessionId = $event['session_id'] ?? null;
        if ($this->sessionId === null && is_string($sessionId) && $sessionId !== '') {
            $this->sessionId = $sessionId;
        }

        match ($type) {
            'assistant' => $this->handleAssistant($event),
            'user' => $this->handleUser($event),
            'tool_use' => $this->handleToolUse($event),
            'tool_result' => $this->handleToolResult($event),
            'result' => $this->handleResult($event),
            'system' => $this->handleSystem($event),
            'runner' => $this->handleRunner($event),
            default => null,
        };
    }

    /**
     * The first line of a runner error, redacted and cut to a readable length, or null for any
     * other runner event. The runner reports SDK start failures this way before any turn output.
     *
     * @param  array<string, mixed>  $event
     */
    public static function runnerError(array $event): ?string
    {
        if (($event['type'] ?? null) !== 'runner' || ($event['event'] ?? null) !== 'error' || ! is_string($event['error'] ?? null)) {
            return null;
        }

        $firstLine = strtok(SecretRedactor::redact($event['error']), "\n");

        return mb_substr(trim($firstLine === false ? '' : $firstLine), 0, 400);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function handleRunner(array $event): void
    {
        $error = self::runnerError($event);

        if ($error !== null && $error !== '') {
            TaskLogger::error($this->task, "Agent runner error: {$error}");
        }

        if (($event['event'] ?? null) === 'memory_pressure') {
            $this->logMemoryPressure($event);
        }

        if (($event['event'] ?? null) === 'auto_mode_unavailable') {
            TaskLogger::warning($this->task, ($event['blocked'] ?? false) === true
                ? 'The turn stopped: ' . self::autoModeOffCause($event) . '.'
                : 'Auto mode is off for this session: ' . self::autoModeOffCause($event) . '.');
        }

        if (($event['event'] ?? null) === 'swept' && is_array($event['commands'] ?? null)) {
            $commands = implode(', ', array_filter($event['commands'], 'is_string'));
            TaskLogger::info($this->task, 'Stopped leftover processes after the final answer: ' . SecretRedactor::redact($commands));
        }

        if (($event['event'] ?? null) === 'shells_stopped' && is_array($event['tasks'] ?? null)) {
            $descriptions = array_filter(array_map(fn (mixed $task): ?string => is_array($task) && is_string($task['description'] ?? null) ? $task['description'] : null, $event['tasks']));
            TaskLogger::info($this->task, 'Stopped commands left running after the final answer: ' . SecretRedactor::redact(implode(', ', $descriptions)));
        }
    }

    /**
     * Why a session runs without auto mode, from an `auto_mode_unavailable` runner line.
     *
     * @param  array<string, mixed>  $event
     */
    public static function autoModeOffCause(array $event): string
    {
        if (($event['reason'] ?? null) === 'repository_settings') {
            $setting = self::autoModeOffSetting($event);

            if (($event['settingsChanged'] ?? false) === true) {
                return 'the Claude settings changed' . ($setting !== null ? " ({$setting})" : '');
            }

            return 'the repository settings turn it off' . ($setting !== null ? " ({$setting})" : '');
        }

        return 'the session runs in ' . (is_string($event['permissionMode'] ?? null) ? $event['permissionMode'] : 'another') . ' mode';
    }

    /**
     * The repository setting that turns auto mode off, as `.claude/<file>: <setting>`, from an `auto_mode_unavailable`
     * runner line; null when the line names none.
     *
     * @param  array<string, mixed>  $event
     */
    public static function autoModeOffSetting(array $event): ?string
    {
        $setting = is_string($event['setting'] ?? null) && $event['setting'] !== '' ? $event['setting'] : null;

        if (! is_string($event['file'] ?? null)) {
            return $setting === null ? null : "Settings {$setting}";
        }

        $file = '.claude/' . basename($event['file']);

        return $setting === null ? $file : "{$file}: {$setting}";
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function logMemoryPressure(array $event): void
    {
        $used = is_numeric($event['usedBytes'] ?? null) ? (int) $event['usedBytes'] : null;
        $limit = is_numeric($event['limitBytes'] ?? null) ? (int) $event['limitBytes'] : null;
        $top = [];

        foreach (is_array($event['top'] ?? null) ? $event['top'] : [] as $process) {
            if (is_array($process) && is_string($process['command'] ?? null) && is_numeric($process['count'] ?? null) && is_numeric($process['rssBytes'] ?? null)) {
                $top[] = ['command' => SecretRedactor::redact($process['command']), 'count' => (int) $process['count'], 'rssBytes' => (int) $process['rssBytes']];
            }
        }

        $usage = $used !== null && $limit !== null
            ? 'Sandbox memory at ' . number_format($used / 1024 ** 3, 1) . ' of ' . SandboxMemory::gigabytes($limit)
            : 'Sandbox memory is nearly full';

        TaskLogger::warning($this->task, $usage . '; told Claude to free memory.' . ($top === [] ? '' : ' Largest: ' . SandboxMemory::describeTop($top) . '.'));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getResultEvent(): ?array
    {
        return $this->resultEvent;
    }

    public function getResultCount(): int
    {
        return $this->resultCount;
    }

    public function getReplayedMessageCount(): int
    {
        return $this->replayedMessageCount;
    }

    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    public function getLastAssistantText(): string
    {
        return $this->lastAssistantText;
    }

    /**
     * Tool results arrive as `tool_result` blocks inside a `user` message
     * -- the mirror of how `tool_use` blocks arrive inside an `assistant`
     * message. The CLI emits no top-level `tool_result` event, so without
     * this the results were dropped and no tool call ever recorded its
     * output.
     *
     * @param  array<string, mixed>  $event
     */
    private function handleUser(array $event): void
    {
        if (($event['isReplay'] ?? false) === true) {
            $this->replayedMessageCount++;

            return;
        }

        $message = $event['message'] ?? [];

        if (! is_array($message)) {
            return;
        }

        $contentBlocks = $message['content'] ?? [];

        if (! is_array($contentBlocks)) {
            return;
        }

        foreach ($contentBlocks as $block) {
            if (! is_array($block) || ($block['type'] ?? '') !== 'tool_result') {
                continue;
            }

            $this->handleToolResult([
                'tool_use_id' => $block['tool_use_id'] ?? null,
                'content' => $this->flattenResultContent($block['content'] ?? ''),
                'is_error' => $block['is_error'] ?? false,
            ]);
        }
    }

    /**
     * A tool_result's content is usually a plain string, but can also be a
     * list of content blocks. Normalize both to text.
     */
    private function flattenResultContent(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        if (! is_array($content)) {
            return '';
        }

        $parts = [];

        foreach ($content as $block) {
            if (is_string($block)) {
                $parts[] = $block;

                continue;
            }

            if (is_array($block) && isset($block['text']) && is_string($block['text'])) {
                $parts[] = $block['text'];
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function handleAssistant(array $event): void
    {
        $message = $event['message'] ?? [];

        if (! is_array($message)) {
            return;
        }

        // Every assistant message carries its own usage, which is the only
        // cost signal left when the CLI exits before its `result` event.
        $usage = $message['usage'] ?? [];
        $this->stats->assistantMessage(
            isset($message['id']) ? (string) $message['id'] : null,
            isset($message['model']) ? (string) $message['model'] : null,
            is_array($usage) ? $usage : [],
        );

        /** @var array<int, array<string, mixed>> $contentBlocks */
        $contentBlocks = $message['content'] ?? [];

        foreach ($contentBlocks as $block) {
            if (($block['type'] ?? '') === 'thinking') {
                $this->logThinking((string) ($block['thinking'] ?? ''));
            }
        }

        // The message's text is logged before its tool calls, so the stream
        // reads as the sentence that introduces the steps that follow.
        $content = $this->extractAssistantText($event);

        if ($content !== '') {
            $this->lastAssistantText = $content;

            // The message is a short preview for list rows; the transcript
            // reads the full text from metadata.
            $isLong = mb_strlen($content) > 500;
            $display = $isLong ? mb_substr($content, 0, 500) . '…' : $content;

            TaskLogger::info($this->task, $display, array_filter([
                'type' => 'assistant',
                'text' => $isLong ? $content : null,
            ]));
        }

        foreach ($contentBlocks as $block) {
            if (($block['type'] ?? '') === 'tool_use') {
                $this->handleToolUse([
                    'name' => $block['name'] ?? 'unknown',
                    'input' => $block['input'] ?? [],
                    'id' => $block['id'] ?? null,
                ]);
            }
        }
    }

    /**
     * A thinking block is stored as an assistant row flagged `thinking`, so
     * the activity stream can tell reasoning from narrative text.
     */
    private function logThinking(string $thought): void
    {
        $thought = trim($thought);

        if ($thought === '') {
            return;
        }

        $isLong = mb_strlen($thought) > 500;

        TaskLogger::info($this->task, $isLong ? mb_substr($thought, 0, 500) . '…' : $thought, array_filter([
            'type' => 'assistant',
            'thinking' => true,
            'text' => $isLong ? $thought : null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function handleToolUse(array $event): void
    {
        $toolName = (string) ($event['tool'] ?? $event['name'] ?? 'unknown');
        /** @var array<string, mixed> $input */
        $input = $event['input'] ?? [];

        $message = $this->formatToolCall($toolName, $input);
        $this->pendingToolName = $toolName;
        $this->stats->toolStarted($toolName);

        $this->pendingToolLog = TaskLogger::info($this->task, $message, [
            'type' => 'tool_use',
            'tool' => $toolName,
            'input' => $this->truncateInput($toolName, $input),
        ]);
        $this->pendingToolBaseMessage = null;

        // Key the call by its tool_use_id so its result attaches to it even
        // if another call starts first.
        $toolId = $event['id'] ?? null;
        if ($toolId !== null) {
            $this->pendingTools[(string) $toolId] = [
                'log' => $this->pendingToolLog,
                'tool' => $toolName,
                'started' => microtime(true),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function handleToolResult(array $event): void
    {
        // Resolve the call this result belongs to by its id, falling back
        // to the most recent call for shapes that carry no id.
        $toolUseId = $event['tool_use_id'] ?? null;
        $pending = $toolUseId !== null ? ($this->pendingTools[(string) $toolUseId] ?? null) : null;

        $log = $pending['log'] ?? $this->pendingToolLog;
        $toolName = $pending['tool'] ?? $this->pendingToolName;

        if (! $log) {
            return;
        }

        $output = (string) ($event['content'] ?? $event['output'] ?? '');
        $isError = ($event['is_error'] ?? false) === true;

        /** @var array<string, mixed> $metadata */
        $metadata = $log->metadata ?? [];
        $metadata['output'] = $this->truncateOutput($output);
        $metadata['output_lines'] = substr_count($output, "\n") + 1;
        $metadata['is_error'] = $isError;

        if ($toolName === 'Bash') {
            $metadata['exit_code'] = $this->extractExitCode($output, $isError);
        }

        if (isset($pending['started'])) {
            $metadata['duration_ms'] = (int) round((microtime(true) - $pending['started']) * 1000);
        }

        $this->stats->toolFinished((string) ($toolName ?? 'unknown'), $isError, $metadata['duration_ms'] ?? null);

        // Strip any heartbeat duration suffix before appending the exit
        // summary so the final message reads "⚡ cmd → exit 0", not
        // "⚡ cmd (3m) → exit 0".
        $message = $this->pendingToolBaseMessage ?? $log->message;
        if ($toolName === 'Bash') {
            $exitCode = $this->extractExitCode($output, $isError);
            $message .= " → exit {$exitCode}";
        }

        $log->update([
            'message' => $message,
            'level' => $isError ? 'warning' : 'info',
            'metadata' => $metadata,
        ]);

        if ($toolUseId !== null) {
            unset($this->pendingTools[(string) $toolUseId]);
        }

        // Only clear the in-flight slot when this result closed out the
        // call the heartbeat is tracking.
        if ($this->pendingToolLog && $this->pendingToolLog->is($log)) {
            $this->pendingToolLog = null;
            $this->pendingToolName = null;
            $this->pendingToolBaseMessage = null;
        }
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function handleResult(array $event): void
    {
        $this->resultEvent = $event;
        $this->resultCount++;
    }

    /**
     * `system` events are mostly the `init` banner, but `api_retry` is the
     * only place the stream says the API pushed back (rate limit,
     * overloaded, server error) before the CLI retried.
     *
     * @param  array<string, mixed>  $event
     */
    private function handleSystem(array $event): void
    {
        if (($event['subtype'] ?? '') !== 'api_retry') {
            return;
        }

        $this->stats->apiRetry((string) ($event['error'] ?? 'unknown'));
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function extractAssistantText(array $event): string
    {
        $message = $event['message'] ?? [];

        if (! is_array($message)) {
            return '';
        }

        /** @var array<int, array<string, mixed>> $content */
        $content = $message['content'] ?? [];
        $parts = [];

        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text = trim((string) ($block['text'] ?? ''));
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function formatToolCall(string $toolName, array $input): string
    {
        return match ($toolName) {
            'Bash' => $this->formatBash($input),
            'Read' => '📄 Reading `' . ($input['file_path'] ?? 'file') . '`',
            'Edit' => '✏️ Editing `' . ($input['file_path'] ?? 'file') . '`',
            'Write' => '📝 Writing `' . ($input['file_path'] ?? 'file') . '`',
            'Grep' => '🔍 Searching for `' . ($input['pattern'] ?? '...') . '`',
            'Glob' => '📂 Finding files: `' . ($input['pattern'] ?? '*') . '`',
            'Agent' => '🤖 Spawning agent: ' . ($input['description'] ?? 'sub-task'),
            'TodoWrite' => $this->formatTodoWrite($input),
            'ToolSearch' => '🔎 Tool search: ' . $this->truncate((string) ($input['query'] ?? ''), 80),
            'WebFetch' => '🌐 Fetching ' . ($input['url'] ?? 'url'),
            'WebSearch' => '🔎 Web search: ' . $this->truncate((string) ($input['query'] ?? ''), 80),
            'NotebookEdit' => '✏️ Editing notebook `' . ($input['notebook_path'] ?? 'notebook') . '`',
            default => str_starts_with($toolName, 'mcp__')
                ? $this->formatMcpCall($toolName, $input)
                : "🔧 {$toolName}",
        };
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function formatTodoWrite(array $input): string
    {
        /** @var array<int, array<string, mixed>>|mixed $todos */
        $todos = $input['todos'] ?? [];

        if (! is_array($todos)) {
            return '✅ TodoWrite';
        }

        foreach ($todos as $todo) {
            if (! is_array($todo)) {
                continue;
            }
            if (($todo['status'] ?? '') === 'in_progress') {
                $activeForm = trim((string) ($todo['activeForm'] ?? ''));
                if ($activeForm !== '') {
                    return '✅ ' . $activeForm;
                }
            }
        }

        $count = count($todos);

        return '✅ Updated ' . $count . ' todo' . ($count === 1 ? '' : 's');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function formatMcpCall(string $toolName, array $input): string
    {
        $stripped = substr($toolName, 5);
        $pos = strpos($stripped, '__');
        if ($pos === false) {
            $server = $stripped;
            $method = '';
        } else {
            $server = substr($stripped, 0, $pos);
            $method = substr($stripped, $pos + 2);
        }

        if (str_starts_with($server, 'claude_ai_')) {
            $server = strtolower(substr($server, 10));
        }

        $summary = $this->summarizeMcpParams($input);

        if ($method === '') {
            return $summary === '' ? "🔌 {$server}" : "🔌 {$server}({$summary})";
        }

        return $summary === '' ? "🔌 {$server}: {$method}" : "🔌 {$server}: {$method}({$summary})";
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function summarizeMcpParams(array $input): string
    {
        $priority = ['query', 'body', 'text', 'message', 'prompt', 'url', 'path', 'file_path', 'issueId', 'id'];

        $picked = [];
        foreach ($priority as $key) {
            if (array_key_exists($key, $input) && $this->isDisplayableScalar($input[$key])) {
                $picked[$key] = $input[$key];
                if (count($picked) === 2) {
                    break;
                }
            }
        }

        if (count($picked) < 2) {
            foreach ($input as $key => $value) {
                if (array_key_exists($key, $picked)) {
                    continue;
                }
                if ($this->isDisplayableScalar($value)) {
                    $picked[$key] = $value;
                    if (count($picked) === 2) {
                        break;
                    }
                }
            }
        }

        $parts = [];
        foreach ($picked as $key => $value) {
            if (is_string($value)) {
                $collapsed = preg_replace('/\s+/', ' ', trim($value)) ?? '';
                $display = $this->truncate($collapsed, 60);
                $parts[] = "{$key}: \"{$display}\"";
            } elseif (is_bool($value)) {
                $parts[] = "{$key}: " . ($value ? 'true' : 'false');
            } else {
                $parts[] = "{$key}: {$value}";
            }
        }

        return implode(', ', $parts);
    }

    private function isDisplayableScalar(mixed $value): bool
    {
        return is_string($value) || is_int($value) || is_bool($value);
    }

    private function truncate(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) . '…' : $value;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function formatBash(array $input): string
    {
        $command = (string) ($input['command'] ?? '');
        $description = (string) ($input['description'] ?? '');

        if ($description !== '') {
            return "⚡ {$description}";
        }

        // Truncate long commands
        $display = mb_strlen($command) > 120
            ? mb_substr($command, 0, 120) . '…'
            : $command;

        return "⚡ `{$display}`";
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function truncateInput(string $toolName, array $input): array
    {
        // Don't store full file contents in metadata
        if ($toolName === 'Write' || $toolName === 'Edit') {
            $truncated = $input;
            if (isset($truncated['content']) && mb_strlen((string) $truncated['content']) > 200) {
                $truncated['content'] = mb_substr((string) $truncated['content'], 0, 200) . '… (truncated)';
            }
            if (isset($truncated['new_string']) && mb_strlen((string) $truncated['new_string']) > 200) {
                $truncated['new_string'] = mb_substr((string) $truncated['new_string'], 0, 200) . '… (truncated)';
            }
            if (isset($truncated['old_string']) && mb_strlen((string) $truncated['old_string']) > 200) {
                $truncated['old_string'] = mb_substr((string) $truncated['old_string'], 0, 200) . '… (truncated)';
            }

            return $truncated;
        }

        return $input;
    }

    private function truncateOutput(string $output): string
    {
        $lines = explode("\n", $output);
        $totalLines = count($lines);

        if ($totalLines <= 20) {
            return $output;
        }

        $head = array_slice($lines, 0, 5);
        $tail = array_slice($lines, -5);

        return implode("\n", $head)
            . "\n\n… (" . ($totalLines - 10) . ' lines hidden) …' . "\n\n"
            . implode("\n", $tail);
    }

    private function formatElapsed(int $seconds): string
    {
        if ($seconds < 60) {
            return "({$seconds}s)";
        }

        $minutes = intdiv($seconds, 60);

        return "({$minutes}m)";
    }

    private function extractExitCode(string $output, bool $isError): int
    {
        if ($isError) {
            // Try to find exit code in error output
            if (preg_match('/Exit code (\d+)/i', $output, $matches)) {
                return (int) $matches[1];
            }

            return 1;
        }

        return 0;
    }
}
