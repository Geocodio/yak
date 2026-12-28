<?php

namespace App\Services\Ask;

use App\Enums\ToolSource;
use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Mcp\ThreadReadAccess;
use App\Mcp\ThreadTarget;
use App\Mcp\ThreadText;
use App\Mcp\ToolCaller;
use App\Mcp\YakToolCatalog;
use App\Models\Artifact;
use App\Models\AskMessage;
use App\Models\AskSession;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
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

    public const string SHOW_PICTURE = 'show_picture';

    public const string CONNECTION_CALL = 'connection_call';

    /** Tools of the catalog that read threads and answer at once. */
    private const array READING = ['find_threads', 'read_thread'];

    public function __construct(private readonly BrokerStreams $streams, private readonly AskPictures $pictures, private readonly ConnectionSensitivity $sensitivity) {}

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

        $definitions[] = [
            'name' => self::SHOW_PICTURE,
            'description' => 'Makes a picture for the answer and returns the line that shows it. Give a title and exactly one source: `svg` for a drawing or chart of your own, `repository` with `path` for an image file in the private copy, such as a screenshot you took there, or `screenshot` with the number of a screenshot that read_thread listed. You see a screenshot before the person does: show it only when it is right.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'description' => 'What the picture shows, in a few words. It stands under the picture.'],
                    'svg' => ['type' => 'string', 'description' => 'One <svg> with xmlns and viewBox="0 0 640 H". The page fills in the colors of the person: use only var(--text), var(--text-2), var(--border-strong), var(--panel), var(--panel-2), var(--accent), var(--accent-soft), var(--ok), var(--ok-soft), var(--warn), var(--warn-soft), var(--fail), var(--fail-soft), var(--info) and var(--info-soft). No background, no font-family, text of 14 px or more. A word needs about 0.6 times its font size per letter, so make each box wide enough.'],
                    'repository' => ['type' => 'string'],
                    'path' => ['type' => 'string', 'description' => 'PNG, JPEG, WebP or GIF, from the root of the repository or absolute.'],
                    'screenshot' => ['type' => 'integer'],
                ],
                'required' => ['title'],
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

        if (in_array($tool, [self::RUN_IN_REPOSITORY, self::SHOW_PICTURE, self::CONNECTION_CALL], true)) {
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
            $this->recordSensitiveThreads($session->user, $message, $tool, $input, (string) $response->content());
            $this->answer($session, $callId, $response->content() . ($tool === 'read_thread' && ! $response->isError() ? $this->screenshotsOf($session, $input) : ''), $response->isError());
        } catch (Throwable $exception) {
            report($exception);
            $this->answer($session, $callId, 'Yak could not read that.', isError: true);
        } finally {
            app()->forgetInstance(ToolCaller::class);
        }
    }

    /**
     * A thread can hold data of a sensitive connection, so the answer can hold it too.
     *
     * @param  array<string, mixed>  $input
     */
    private function recordSensitiveThreads(?User $person, AskMessage $message, string $tool, array $input, string $result): void
    {
        // Each line of a list of threads starts with an id.
        $ids = $tool === 'read_thread' ? [(string) ($input['thread'] ?? '')] : (preg_match_all('/^(\w+) \| /m', $result, $lines) ? $lines[1] : []);

        foreach (Thread::query()->withoutGlobalScopes()->whereIn('public_id', $ids)->get() as $thread) {
            // A refused read brought nothing, and the page must not name what a hidden thread used.
            if (! ThreadReadAccess::mayRead($person, null, $thread)) {
                continue;
            }

            $message->addSensitiveConnections($this->sensitivity->sensitiveUsesOf($thread)->map(fn (Connection $connection): int => $connection->id));
        }
    }

    /**
     * The screenshots of the thread that was read, which this conversation can show.
     *
     * @param  array<string, mixed>  $input
     */
    private function screenshotsOf(AskSession $session, array $input): string
    {
        $thread = ThreadTarget::find($input['thread'] ?? null);

        if ($thread === null || ! ThreadReadAccess::mayRead($session->user, null, $thread)) {
            return '';
        }

        $lines = $this->pictures->ofThread($thread)->map(fn (Artifact $picture): string => "{$picture->id} | " . ThreadText::oneLine((string) ($picture->caption ?? $picture->filename)));

        return $lines->isEmpty() ? '' : "\n\nScreenshots of this thread, for " . self::SHOW_PICTURE . ":\n" . $lines->implode("\n");
    }

    /** `$image` is WebP that Claude looks at. */
    public function answer(AskSession $session, string $callId, string $text, bool $isError = false, ?string $image = null): void
    {
        if ($session->refresh()->ended_at === null) {
            $this->streams->command($session->channel(), ['type' => 'tool_result', 'call_id' => $callId, 'is_error' => $isError, 'content' => $text, ...($image === null ? [] : ['image' => ['data' => base64_encode($image), 'mimeType' => 'image/webp']])]);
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
            // Without its title: this line is not encrypted, and Claude wrote the title from what it read.
            $tool === self::SHOW_PICTURE => isset($input['svg']) ? 'Drawing' : 'Getting a screenshot',
            $tool === 'find_threads' => 'Looking for threads',
            default => 'Reading a thread',
        };
    }
}
