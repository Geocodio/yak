<?php

namespace App\Services\Ask;

use App\Enums\ToolSource;
use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Mcp\ToolCaller;
use App\Mcp\YakToolCatalog;
use App\Models\AskMessage;
use App\Models\AskSession;
use App\Models\Connection;
use App\Models\User;
use App\Services\Connections\ThreadConnections;
use App\Services\Threads\Contracts\BrokerStreams;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Throwable;

/**
 * The tools of a conversation. Each one only reads, or works in the person's own sandbox, because nobody approves a step
 * here. They act in the name of the person who asked, so they reach what that person can open and nothing else.
 */
class AskTools
{
    public const string RUN_IN_REPOSITORY = 'run_in_repository';

    public const string CONNECTION_CALL = 'connection_call';

    /** Tools of the catalog that read threads and answer at once. */
    private const array READING = ['find_threads', 'read_thread'];

    public function __construct(private readonly BrokerStreams $streams) {}

    /**
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, alwaysLoad: bool}>
     */
    public function definitions(): array
    {
        $definitions = [];

        foreach (self::READING as $name) {
            $definition = YakToolCatalog::find($name)?->toArray();

            if ($definition !== null) {
                $definitions[] = ['name' => $name, 'description' => $definition['description'] ?? '', 'inputSchema' => $definition['inputSchema'] ?? [], 'alwaysLoad' => true];
            }
        }

        $definitions[] = [
            'name' => self::RUN_IN_REPOSITORY,
            'description' => 'Runs one shell command in a private copy of a repository, on the newest default branch, with no network. Use rg, git log and sed to read code. The first call for a repository takes a few seconds. Output is cut in the middle when it is long.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'repository' => ['type' => 'string', 'description' => 'The repository, as in the list of repositories the person can open.'],
                    'command' => ['type' => 'string', 'description' => 'A bash command. It starts in the root of the repository.'],
                    'timeout_seconds' => ['type' => 'integer', 'minimum' => 1, 'maximum' => AskSandboxes::LONGEST_COMMAND_SECONDS, 'description' => 'Default 60.'],
                ],
                'required' => ['repository', 'command'],
            ],
            'alwaysLoad' => true,
        ];

        return $definitions;
    }

    /**
     * The connections this person may use, with the tools that only read.
     *
     * @return list<array{slug: string, name: string, tools: list<array{name: string, description: string, inputSchema: array<string, mixed>|object}>}>
     */
    public function connections(User $person): array
    {
        return app(ThreadConnections::class)->forPerson($person);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(AskSession $session, AskMessage $message, string $callId, string $tool, array $input): void
    {
        // The broker can deliver a line twice; the second one must not run the tool again.
        if (! Cache::add("ask:tool-call:{$session->id}:{$callId}", true, 3600)) {
            return;
        }

        if ($tool === self::RUN_IN_REPOSITORY || $tool === self::CONNECTION_CALL) {
            AnswerAskToolCallJob::dispatch($session->id, $message->id, $callId, $tool, $input);

            return;
        }

        $reader = in_array($tool, self::READING, true) ? YakToolCatalog::find($tool) : null;

        if ($reader === null) {
            $this->answer($session, $callId, "There is no tool {$tool} in this conversation.", isError: true);

            return;
        }

        app()->instance(ToolCaller::class, new ToolCaller($session->user, null, ToolSource::Device, $callId));

        try {
            $response = app()->call([$reader, 'handle'], ['request' => new Request($input)]);
            $this->answer($session, $callId, (string) $response->content(), $response->isError());
        } catch (Throwable $exception) {
            report($exception);
            $this->answer($session, $callId, 'Yak could not read that.', isError: true);
        } finally {
            app()->forgetInstance(ToolCaller::class);
        }
    }

    public function answer(AskSession $session, string $callId, string $text, bool $isError = false): void
    {
        if ($session->refresh()->ended_at === null) {
            $this->streams->command($session->channel(), ['type' => 'tool_result', 'call_id' => $callId, 'is_error' => $isError, 'content' => $text]);
        }
    }

    /**
     * What the person reads while a tool works.
     *
     * @param  array<string, mixed>  $input
     */
    public static function activity(string $toolName, array $input): string
    {
        [, $server, $tool] = [...explode('__', $toolName, 3), '', ''];

        return match (true) {
            $server !== 'yak' => 'Looking in ' . (Connection::query()->where('slug', $server)->value('name') ?? 'a connection'),
            $tool === self::RUN_IN_REPOSITORY => 'Reading ' . (is_string($input['repository'] ?? null) ? mb_substr($input['repository'], 0, 100) : 'code'),
            $tool === 'find_threads' => 'Looking for threads',
            default => 'Reading a thread',
        };
    }
}
