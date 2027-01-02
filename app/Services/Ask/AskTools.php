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
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Connections\ThreadConnections;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Throwable;

/**
 * The tools of a conversation. Each one only reads, works in the person's own sandbox or fills in a form that the person
 * sends, because nobody approves a step here. They act in the name of the person who asked, so they reach what that person can open and nothing else.
 */
class AskTools
{
    public const string RUN_IN_REPOSITORY = 'run_in_repository';

    public const string SHOW_PICTURE = 'show_picture';

    public const string PREPARE_THREAD = 'prepare_thread';

    public const string OPEN_ATTACHMENT = 'open_attachment';

    public const string CONNECTION_CALL = 'connection_call';

    /** What the form takes. */
    private const int TITLE_CHARACTERS = 120;

    private const int DESCRIPTION_CHARACTERS = 4000;

    /** Tools of the catalog that read threads and answer at once. */
    private const array READING = ['find_threads', 'read_thread'];

    public function __construct(private readonly BrokerStreams $streams, private readonly AskPictures $pictures, private readonly ConnectionSensitivity $sensitivity, private readonly AskSandboxes $sandboxes) {}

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

        $definitions[] = [
            'name' => self::OPEN_ATTACHMENT,
            'description' => 'Opens a file that the person sent in this conversation. You see an image, and you read a text file or the text of a PDF. Give `page` to see one page of a PDF, for example when it has a chart, a layout or no text.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'file' => ['type' => 'integer', 'description' => 'The number of the file, as in the list with the question.'],
                    'part' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Long text comes in parts. Default 1.'],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only for a PDF: the page to look at.'],
                ],
                'required' => ['file'],
            ],
            'alwaysLoad' => true,
        ];

        $definitions[] = [
            'name' => self::PREPARE_THREAD,
            'description' => 'Prepares a thread, where Yak does real work. A form with what you write opens under your answer, and the person checks it and starts it. One thread per answer: a second call replaces the first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'maxLength' => self::TITLE_CHARACTERS, 'description' => 'What should happen, in a few words, such as "Search the docs from the command palette".'],
                    'description' => ['type' => 'string', 'maxLength' => self::DESCRIPTION_CHARACTERS, 'description' => 'The full request, without the title. The thread sees nothing else of this conversation, so say what the person wants and what you found out that helps, such as a file, a cause or a link. Leave out what is not about the work: teammates can read it.'],
                    'repository' => ['type' => 'string', 'description' => 'Where the work is, as in the list of repositories the person can open. Leave it out when you cannot tell: the person then picks one.'],
                    'files' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The numbers of files of this conversation that the work needs, such as the screenshot of the problem. The thread gets a copy. Name a file in the description by its name, not by its label.'],
                    'kind' => ['type' => 'string', 'enum' => ['fix', 'research'], 'description' => 'fix changes code and opens a pull request. research reads and reports.'],
                ],
                'required' => ['title', 'description', 'kind'],
            ],
            'alwaysLoad' => true,
        ];

        return $definitions;
    }

    /**
     * A review question only reads the code of its pull request: no threads, no connections, no forms.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, alwaysLoad: bool}>
     */
    public function reviewDefinitions(): array
    {
        return [[
            'name' => self::RUN_IN_REPOSITORY,
            'description' => 'Runs one shell command in a private copy of the repository at the newest commit of the pull request, with no network. Use rg, git diff, git log and sed. The first call takes a few seconds. Output is cut in the middle when it is long.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'command' => ['type' => 'string', 'description' => 'A bash command. It starts in the root of the repository.'],
                    'timeout_seconds' => ['type' => 'integer', 'minimum' => 1, 'maximum' => AskSandboxes::LONGEST_COMMAND_SECONDS, 'description' => 'Default 60.'],
                ],
                'required' => ['command'],
            ],
            'alwaysLoad' => true,
        ]];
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

        if ($message->isAboutReview() && $tool !== self::RUN_IN_REPOSITORY) {
            $this->answer($session, $callId, "There is no tool {$tool} for a question about a review.", isError: true);

            return;
        }

        if (in_array($tool, [self::RUN_IN_REPOSITORY, self::SHOW_PICTURE, self::OPEN_ATTACHMENT, self::CONNECTION_CALL], true)) {
            AnswerAskToolCallJob::dispatch($session->id, $message->id, $callId, $tool, $input);

            return;
        }

        if ($tool === self::PREPARE_THREAD) {
            $this->prepareThread($session, $message, $callId, $input);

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
            $this->recordThreads($session->user, $message, $tool, $input, (string) $response->content());
            $this->answer($session, $callId, $response->content() . ($tool === 'read_thread' && ! $response->isError() ? $this->screenshotsOf($session, $input) : ''), $response->isError());
        } catch (Throwable $exception) {
            report($exception);
            $this->answer($session, $callId, 'Yak could not read that.', isError: true);
        } finally {
            app()->forgetInstance(ToolCaller::class);
        }
    }

    /**
     * Keeps the thread for the form under the answer. Nothing starts here.
     *
     * @param  array<string, mixed>  $input
     */
    private function prepareThread(AskSession $session, AskMessage $message, string $callId, array $input): void
    {
        $validator = Validator::make($input, [
            'title' => ['required', 'string', 'max:' . self::TITLE_CHARACTERS],
            'description' => ['required', 'string', 'max:' . self::DESCRIPTION_CHARACTERS],
            'repository' => ['nullable', 'string'],
            'kind' => ['required', 'in:fix,research'],
            'files' => ['nullable', 'array', 'max:' . (int) config('yak.attachments.max_files')],
            'files.*' => ['integer', 'distinct'],
        ]);

        if ($validator->fails()) {
            $this->answer($session, $callId, $validator->errors()->first(), isError: true);

            return;
        }

        $slug = $input['repository'] ?? null;

        if ($slug !== null && ($session->user === null || ! $this->sandboxes->repositoriesFor($session->user)->contains('slug', $slug))) {
            $this->answer($session, $callId, 'The person cannot open a repository with this name. Use a name of the list, or leave it out.', isError: true);

            return;
        }

        $files = array_values(array_map(intval(...), $input['files'] ?? []));

        if ($files !== [] && ($session->user === null || TaskAttachment::query()->whereIn('ask_message_id', $session->user->askMessages()->select('id'))->whereKey($files)->count() !== count($files))) {
            $this->answer($session, $callId, 'This conversation has no file with one of these numbers.', isError: true);

            return;
        }

        // The id stays right when the repository gets another name.
        $message->addRepositories(Repository::query()->withoutVisibilityScope()->where('slug', $slug)->pluck('id'));
        $message->update(['thread_draft' => [
            'title' => SecretRedactor::redact(ThreadText::oneLine($input['title'])),
            'description' => SecretRedactor::redact(trim($input['description'])),
            'repo' => $slug,
            'kind' => $input['kind'],
            'files' => $files,
        ]]);
        $this->answer($session, $callId, 'The form opens under your answer. Say in one short sentence that the thread is ready to check and start' . ($slug === null ? ', and that the person picks its repository' : '') . '. Do not repeat its text, and do not say that it runs.');
    }

    /**
     * An answer can hold what the threads that were read hold: data of their sensitive connections and of their repositories.
     *
     * @param  array<string, mixed>  $input
     */
    private function recordThreads(?User $person, AskMessage $message, string $tool, array $input, string $result): void
    {
        // Each line of a list of threads starts with an id.
        $ids = $tool === 'read_thread' ? [(string) ($input['thread'] ?? '')] : (preg_match_all('/^(\w+) \| /m', $result, $lines) ? $lines[1] : []);

        foreach (Thread::query()->withoutGlobalScopes()->whereIn('public_id', $ids)->get() as $thread) {
            // A refused read brought nothing, and the page must not name what a hidden thread used.
            if (! ThreadReadAccess::mayRead($person, null, $thread)) {
                continue;
            }

            $message->addSensitiveConnections($this->sensitivity->sensitiveUsesOf($thread)->map(fn (Connection $connection): int => $connection->id));
            $message->addRepositoriesOf($thread);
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
            $tool === self::OPEN_ATTACHMENT => 'Opening your file',
            $tool === self::PREPARE_THREAD => 'Preparing a thread',
            $tool === 'find_threads' => 'Looking for threads',
            default => 'Reading a thread',
        };
    }
}
