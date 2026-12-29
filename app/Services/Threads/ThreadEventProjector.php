<?php

namespace App\Services\Threads;

use App\Agents\ClaudeCodeOutputParser;
use App\Services\CiFailure\CiFailureOutcome;
use App\Services\ClaudeAccounts\ClaudeApiError;
use App\Services\FollowUpSummaryParser;
use App\Services\WorkSummaryParser;
use App\Support\Markdown;
use App\Support\ReplyTrailers;

/**
 * Reduces a runner line to the compact events the thread page shows. Streaming
 * deltas are not projected here; the DeltaBatcher handles them.
 */
class ThreadEventProjector
{
    public const MAX_TOOL_RESULT_CHARACTERS = 4000;

    private const int FIRST_SHOWN_RETRY = 3;

    /** The page draws the rows of a query result as a chart or a table, so it keeps more of them. */
    public const MAX_QUERY_RESULT_CHARACTERS = 20000;

    /**
     * @param  array<string, mixed>  $line
     * @param  bool  $hasOpenBlock  whether a streaming block is open when the line arrives
     * @param  bool  $tagsAgents  whether a line an agent wrote is tagged with its agentId
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    public function project(array $line, bool $hasOpenBlock = false, bool $tagsAgents = true): array
    {
        $entries = $this->projectLine($line, $hasOpenBlock);
        $agentId = $line['agent_id'] ?? $line['parent_tool_use_id'] ?? null;

        // A line an agent wrote is tagged with the agent, so Claude's own transcript can leave it out.
        if (! $tagsAgents || ! is_string($agentId) || $agentId === '' || ! in_array($line['type'] ?? null, ['assistant', 'user'], true)) {
            return $entries;
        }

        return array_map(fn (array $entry): array => $entry['type'] === 'entry' ? [...$entry, 'data' => [...$entry['data'], 'agentId' => $agentId]] : $entry, $entries);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    private function projectLine(array $line, bool $hasOpenBlock): array
    {
        return match ($line['type'] ?? null) {
            'assistant' => ! $this->isAgentLine($line) && ClaudeApiError::isToldByYak($line) ? [] : $this->assistant($line),
            'user' => $this->user($line, $hasOpenBlock),
            'system' => $this->system($line),
            'result' => [$this->entry($this->withHtml([
                'role' => 'result',
                'subtype' => $line['subtype'] ?? null,
                'isError' => ($line['is_error'] ?? false) === true,
                'text' => is_string($line['result'] ?? null) && ! ClaudeApiError::isToldByYak($line) ? $line['result'] : null,
                ...(($apiError = ClaudeApiError::fromLine($line)) === null ? [] : ['cause' => $apiError->value]),
                'costUsd' => $line['total_cost_usd'] ?? null,
                'durationMs' => $line['duration_ms'] ?? null,
                'numTurns' => $line['num_turns'] ?? null,
            ]))],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isAgentLine(array $line): bool
    {
        return ($line['parent_tool_use_id'] ?? null) !== null || ($line['agent_id'] ?? null) !== null;
    }

    /**
     * The session's start, a compaction while it runs and the point where one ended. A compaction of an
     * agent's own context is not shown.
     *
     * @param  array<string, mixed>  $line
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    private function system(array $line): array
    {
        $isAgentLine = $this->isAgentLine($line);
        $apiError = ClaudeApiError::fromLine($line);
        $metadata = (array) ($line['compact_metadata'] ?? []);

        return match (true) {
            ($line['subtype'] ?? null) === 'init' => [$this->entry(array_filter([
                'role' => 'system',
                'subtype' => 'init',
                'model' => $line['model'] ?? null,
                'sessionId' => $line['session_id'] ?? null,
            ], fn (mixed $value): bool => $value !== null))],
            $isAgentLine => [],
            // The first tries take a second or two together, too short to tell anyone.
            $apiError !== null => (int) ($line['attempt'] ?? 0) < self::FIRST_SHOWN_RETRY ? [] : [$this->entry([
                'role' => 'system',
                'subtype' => 'api_retry',
                'cause' => $apiError->value,
                'attempt' => (int) $line['attempt'],
                'maxRetries' => (int) ($line['max_retries'] ?? 0),
            ])],
            ($line['subtype'] ?? null) === 'status' && ($line['status'] ?? null) === 'compacting' => [$this->entry(['role' => 'system', 'subtype' => 'compacting'])],
            ($line['subtype'] ?? null) === 'compact_boundary' => [$this->entry([
                'role' => 'system',
                'subtype' => 'compact_boundary',
                'trigger' => ($metadata['trigger'] ?? null) === 'manual' ? 'manual' : 'auto',
                'preTokens' => is_int($metadata['pre_tokens'] ?? null) ? $metadata['pre_tokens'] : null,
                'postTokens' => is_int($metadata['post_tokens'] ?? null) ? $metadata['post_tokens'] : null,
                'durationMs' => is_int($metadata['duration_ms'] ?? null) ? $metadata['duration_ms'] : null,
            ])],
            default => [],
        };
    }

    /**
     * Adds server-rendered Markdown (`html`) to the text of a result entry and of each assistant
     * text block, so the page shows formatted text. Entries stored before `html` existed get it
     * here when they are read back.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function withHtml(array $data): array
    {
        if (($data['role'] ?? null) === 'result' && is_string($data['text'] ?? null)) {
            $data['text'] = self::forReading($data['text']);
            $data['html'] = Markdown::toHtml($data['text']);
            $data = array_merge($data, self::summary($data['text']));
        }

        if (($data['role'] ?? null) === 'assistant') {
            $data['blocks'] = array_map(
                fn (mixed $block): mixed => is_array($block) && ($block['type'] ?? null) === 'text' && (! isset($block['html']) || self::holdsMachineMarkup((string) ($block['text'] ?? '')))
                    ? self::withHtmlBlock($block)
                    : $block,
                (array) ($data['blocks'] ?? []),
            );
        }

        return $data;
    }

    /**
     * The text as people read it: without a clarification block that parses as questions (the page shows those as a form),
     * with a ci_diagnosis block written out as Markdown, and without the CI failure outcome line.
     */
    private static function forReading(string $text): string
    {
        $text = self::withoutInternalLines($text);

        $text = ClaudeCodeOutputParser::extractClarificationQuestions($text) === [] ? $text : ClaudeCodeOutputParser::stripClarificationBlock($text);

        $text = ClaudeCodeOutputParser::formatCiDiagnosisBlock($text);
        $text = ReplyTrailers::strip($text);

        return str_contains($text, 'CI-FAILURE-OUTCOME:') ? (string) CiFailureOutcome::withoutLine($text) : $text;
    }

    /**
     * The lines that Yak and the agent write for themselves: the visual capture status, the attribution of the agent
     * and a link to its session. A person never reads them in a reply.
     */
    private const INTERNAL_LINES = '/^[ \t>*_\x{1F916}\x{FE0F}\[]*(?:Generated with\b|Co-Authored-By:|Claude-Session:|Visual capture:)[^\n]*(?:\n|$)|^[ \t]*<?https?:\/\/claude\.ai\/code\/session_[\w-]+>?[ \t]*(?:\n|$)/imu';

    /**
     * Whether the text holds one of the internal lines.
     */
    private static function hasInternalLines(string $text): bool
    {
        return preg_match(self::INTERNAL_LINES, $text) === 1;
    }

    private static function withoutInternalLines(string $text): string
    {
        return self::hasInternalLines($text) ? rtrim((string) preg_replace(self::INTERNAL_LINES, '', $text)) : $text;
    }

    /**
     * Whether stored text still holds a block or line that forReading() rewrites, so its stored html is out of date.
     */
    private static function holdsMachineMarkup(string $text): bool
    {
        return self::hasInternalLines($text) || str_contains($text, '```ci_diagnosis') || str_contains($text, 'CI-FAILURE-OUTCOME:') || ReplyTrailers::holds($text) || FollowUpSummaryParser::isSummary($text) || WorkSummaryParser::isSummary($text);
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    private static function withHtmlBlock(array $block): array
    {
        $text = self::forReading((string) ($block['text'] ?? ''));

        return array_merge($block, ['text' => $text, 'html' => Markdown::toHtml($text)], self::summary($text));
    }

    /**
     * A follow-up run's summary split for the run summary card: each change, each reply to a review comment
     * by the comment's id, and the rewritten PR description, under a `summary` key. The closing
     * summary of work without a pull request goes under a `workSummary` key. Empty for any other text.
     *
     * @return array{summary?: array{changes: list<string>, introHtml: string, replies: list<array{commentId: int, html: string}>, descriptionHtml: string|null}, workSummary?: array{summaryHtml: string, checks: list<string>, restHtml: string}}
     */
    private static function summary(string $text): array
    {
        if (WorkSummaryParser::isSummary($text)) {
            $work = WorkSummaryParser::parse($text);

            return ['workSummary' => [
                'summaryHtml' => Markdown::toHtml($work['summary']),
                'checks' => array_map(fn (string $item): string => Markdown::toHtml($item), $work['checks']),
                'restHtml' => Markdown::toHtml($work['rest']),
            ]];
        }

        if (! FollowUpSummaryParser::isSummary($text)) {
            return [];
        }

        $parsed = (new FollowUpSummaryParser)->parse($text);
        $changes = FollowUpSummaryParser::listItems($parsed->changes);
        $replies = [];

        foreach ($parsed->replies as $commentId => $reply) {
            $replies[] = ['commentId' => $commentId, 'html' => Markdown::toHtml($reply)];
        }

        return ['summary' => [
            'changes' => array_map(fn (string $item): string => Markdown::toHtml($item), $changes['items']),
            'introHtml' => $changes['rest'] === '' ? '' : Markdown::toHtml($changes['rest']),
            'replies' => $replies,
            'descriptionHtml' => $parsed->description === null ? null : Markdown::toHtml($parsed->description),
        ]];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    private function assistant(array $line): array
    {
        $message = (array) ($line['message'] ?? []);
        $blocks = [];

        foreach ((array) ($message['content'] ?? []) as $block) {
            $blocks[] = match ($block['type'] ?? null) {
                'text' => ['type' => 'text', 'text' => (string) ($block['text'] ?? '')],
                'thinking' => ['type' => 'thinking', 'text' => (string) ($block['thinking'] ?? '')],
                'tool_use' => ['type' => 'tool_use', 'id' => $block['id'] ?? null, 'name' => $block['name'] ?? null, 'input' => $block['input'] ?? (object) []],
                default => null,
            };
        }

        $blocks = array_values(array_filter($blocks));

        return $blocks === [] ? [] : [$this->entry($this->withHtml(['role' => 'assistant', 'messageId' => $message['id'] ?? null, 'blocks' => $blocks]))];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    private function user(array $line, bool $hasOpenBlock): array
    {
        if (($line['isSynthetic'] ?? false) === true) {
            return $hasOpenBlock ? [['type' => 'stream.reset', 'data' => []]] : [];
        }

        $content = $line['message']['content'] ?? null;
        $entries = [];

        if (is_string($line['uuid'] ?? null) && ($text = $this->promptText($content)) !== null) {
            // The CLI writes this marker for every message an interrupt dropped; it is not something the person typed.
            if (str_starts_with(trim($text), '[Request interrupted by user')) {
                return [];
            }

            return [$this->entry(['role' => 'user', 'uuid' => $line['uuid'], 'text' => $text, 'kind' => 'prompt'])];
        }

        foreach (is_array($content) ? $content : [] as $block) {
            if (($block['type'] ?? null) !== 'tool_result') {
                continue;
            }

            $text = $this->resultText($block['content'] ?? '');
            $limit = preg_match('/^(?:<data boundary="[^"]*">\s*)?\{"(?:query_handle|returned)":/', $text) === 1 ? self::MAX_QUERY_RESULT_CHARACTERS : self::MAX_TOOL_RESULT_CHARACTERS;
            $isTruncated = mb_strlen($text) > $limit;

            $entries[] = $this->entry([
                'role' => 'tool_result',
                'toolUseId' => $block['tool_use_id'] ?? null,
                'isError' => ($block['is_error'] ?? false) === true,
                'text' => $isTruncated ? mb_substr($text, 0, $limit) : $text,
            ] + ($isTruncated ? ['truncated' => true] : []));
        }

        return $entries;
    }

    private function promptText(mixed $content): ?string
    {
        if (is_string($content)) {
            return $content;
        }

        $parts = array_filter((array) $content, fn (mixed $part): bool => is_array($part) && ($part['type'] ?? null) === 'text');

        return $parts === [] ? null : implode("\n", array_map(fn (array $part): string => (string) ($part['text'] ?? ''), $parts));
    }

    /**
     * The type, content index and message id of a `stream_event` line, or null for any other line
     * and for one an agent wrote. The message id comes from `api_message_id`, which every stream
     * line carries; a `message_start` also names it inside the event.
     *
     * @param  array<string, mixed>  $line
     * @return array{type: string, index: int, messageId: ?string}|null
     */
    public function streamEvent(array $line): ?array
    {
        if (($line['type'] ?? null) !== 'stream_event' || ($line['parent_tool_use_id'] ?? null) !== null || ($line['agent_id'] ?? null) !== null) {
            return null;
        }

        $event = (array) ($line['event'] ?? []);
        $messageId = $line['api_message_id'] ?? $event['message']['id'] ?? null;

        return [
            'type' => (string) ($event['type'] ?? ''),
            'index' => (int) ($event['index'] ?? 0),
            'messageId' => is_string($messageId) ? $messageId : null,
        ];
    }

    /**
     * Extracts the streamed text of a `stream_event` content block delta. Tool input is not
     * streamed: tool steps show once their assistant line arrives.
     *
     * @param  array<string, mixed>  $line
     * @return array{index: int, kind: string, text: string}|null
     */
    public function delta(array $line): ?array
    {
        $streamEvent = $this->streamEvent($line);

        if ($streamEvent === null || $streamEvent['type'] !== 'content_block_delta') {
            return null;
        }

        $delta = (array) ($line['event']['delta'] ?? []);

        [$kind, $text] = match ($delta['type'] ?? null) {
            'text_delta' => ['text', $delta['text'] ?? null],
            'thinking_delta' => ['thinking', $delta['thinking'] ?? null],
            default => [null, null],
        };

        if ($kind === null || ! is_string($text) || $text === '') {
            return null;
        }

        return ['index' => $streamEvent['index'], 'kind' => $kind, 'text' => $text];
    }

    private function resultText(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        // An image part has no text; it must not leave an empty line that reads as output.
        return implode("\n", array_map(
            fn (array $part): string => (string) $part['text'],
            array_filter((array) $content, fn (mixed $part): bool => is_array($part) && isset($part['text'])),
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{type: string, data: array<string, mixed>}
     */
    private function entry(array $data): array
    {
        return ['type' => 'entry', 'data' => $data];
    }
}
