<?php

namespace App\Jobs\Ask;

use App\Enums\AskMessageState;
use App\Events\AskMessageChanged;
use App\Facades\Prompts;
use App\Models\AskMessage;
use App\Models\AskSandbox;
use App\Models\AskSession;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\Ask\AskAttachments;
use App\Services\Ask\AskPictures;
use App\Services\Ask\AskSandboxes;
use App\Services\Ask\AskSessions;
use App\Services\Ask\AskTools;
use App\Services\Ask\PictureRefused;
use App\Services\Automations\ConnectionToolKind;
use App\Services\Connections\ConnectionAccess;
use App\Services\Connections\ConnectionCaller;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs a tool of a conversation that takes time and answers Claude. Without a free place for a sandbox it comes back
 * every second. The payload is encrypted, because the input can repeat what the person asked.
 */
class AnswerAskToolCallJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const int ASK_AGAIN_SECONDS = 1;

    /** Released on purpose while it waits, so only an exception counts. */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 600;

    public readonly int $dispatchedAt;

    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(public readonly int $sessionId, public readonly int $messageId, public readonly string $callId, public readonly string $tool, public readonly array $input)
    {
        $this->dispatchedAt = now()->getTimestamp();
        $this->onQueue('yak-ask');
    }

    public function retryUntil(): CarbonInterface
    {
        return now()->setTimestamp($this->dispatchedAt)->addSeconds(AskSessions::TOOL_TIMEOUT_SECONDS);
    }

    public function handle(AskTools $tools, AskSandboxes $sandboxes, ConnectionCaller $connections, AskPictures $pictures, AskAttachments $attachments): void
    {
        $session = AskSession::query()->live()->with('user')->find($this->sessionId);
        $message = AskMessage::query()->where('state', AskMessageState::Running)->find($this->messageId);

        // A call of a stopped question never runs for the next one, which can have the same session.
        if ($session?->user === null || $message === null || $session->ask_message_id !== $message->id) {
            return;
        }

        match ($this->tool) {
            AskTools::CONNECTION_CALL => $this->callConnection($session, $session->user, $message, $tools, $connections),
            AskTools::SHOW_PICTURE => $this->showPicture($session, $session->user, $message, $tools, $sandboxes, $pictures),
            AskTools::OPEN_ATTACHMENT => $this->openAttachment($session, $session->user, $tools, $attachments),
            default => $this->runInRepository($session, $session->user, $message, $tools, $sandboxes),
        };
    }

    private function openAttachment(AskSession $session, User $person, AskTools $tools, AskAttachments $attachments): void
    {
        try {
            [$text, $image] = $attachments->open($person, (int) ($this->input['file'] ?? 0), (int) ($this->input['part'] ?? 1), isset($this->input['page']) ? (int) $this->input['page'] : null);
        } catch (PictureRefused $refusal) {
            $tools->answer($session, $this->callId, $refusal->getMessage(), isError: true);

            return;
        }

        $tools->answer($session, $this->callId, $text, image: $image);
    }

    private function showPicture(AskSession $session, User $person, AskMessage $message, AskTools $tools, AskSandboxes $sandboxes, AskPictures $pictures): void
    {
        $title = (string) ($this->input['title'] ?? '');

        try {
            if (isset($this->input['svg'])) {
                $picture = $pictures->keepDrawing($message, $title, (string) $this->input['svg']);
                $image = null;
            } else {
                $bytes = isset($this->input['screenshot'])
                    ? $pictures->fromThread($person, $message, (int) $this->input['screenshot'])
                    : $this->fileOfRepository($person, $message, $sandboxes);

                if ($bytes === null) {
                    return;
                }

                [$picture, $image] = $pictures->keepImage($message, $title, $bytes);
            }
        } catch (PictureRefused $refusal) {
            $tools->answer($session, $this->callId, $refusal->getMessage(), isError: true);

            return;
        }

        $tools->answer($session, $this->callId, ($image === null ? '' : "This is the picture. Is it the right page, loaded and without an error? When it is not, leave it out.\n\n") . "To show it, write this line in the answer, with an empty line before and after it:\n\n" . AskPictures::line($picture), image: $image);
    }

    /**
     * Null while no sandbox is free: the job comes back.
     *
     * @throws PictureRefused
     */
    private function fileOfRepository(User $person, AskMessage $message, AskSandboxes $sandboxes): ?string
    {
        $repository = $sandboxes->repositoriesFor($person)->firstWhere('slug', (string) ($this->input['repository'] ?? ''));
        $path = (string) ($this->input['path'] ?? '');

        if ($repository === null || $path === '') {
            throw new PictureRefused('Give svg, or repository with path, or screenshot. The repository must be one the person can open.');
        }

        // One byte more than allowed, so that a file which is cut here is refused and not shown in part.
        $bytes = $sandboxes->read($person, $repository, $path, AskPictures::MAX_BYTES + 1);

        if ($bytes === null) {
            $this->waitForSandbox($person, $message, $repository);
        } else {
            $message->addRepositories([$repository->id]);
        }

        return $bytes;
    }

    private function callConnection(AskSession $session, User $person, AskMessage $message, AskTools $tools, ConnectionCaller $connections): void
    {
        $connection = Connection::query()->where('slug', (string) ($this->input['connection'] ?? ''))->first();
        $tool = (string) ($this->input['tool'] ?? '');

        if ($connection === null || ! app(ConnectionToolKind::class)->isRead($connection, $tool)) {
            $tools->answer($session, $this->callId, 'This conversation can only use tools that read.', isError: true);

            return;
        }

        // First, so a thread that starts from this answer is private whatever happens next. A refused call brings nothing.
        $message->addSensitiveConnections($connection->is_sensitive && app(ConnectionAccess::class)->mayUse($person, $connection) ? [$connection->id] : []);
        $answer = $connections->call($connection, $person, $tool, (array) ($this->input['arguments'] ?? []), callId: $this->callId, isPrivate: true);
        $text = $connection->is_sensitive && ! $answer->isError ? Prompts::render('partials-sensitive-connections') . "\n\n" . $answer->text : $answer->text;
        $tools->answer($session, $this->callId, $text, $answer->isError);
    }

    private function runInRepository(AskSession $session, User $person, AskMessage $message, AskTools $tools, AskSandboxes $sandboxes): void
    {
        $repositories = $sandboxes->repositoriesFor($person);
        // A review question reads its own pull request, whatever Claude names.
        $repository = $message->isAboutReview() ? $repositories->firstWhere('id', $message->review_repository_id) : $repositories->firstWhere('slug', (string) ($this->input['repository'] ?? ''));
        $command = (string) ($this->input['command'] ?? '');

        if ($repository === null || $command === '') {
            $tools->answer($session, $this->callId, $repository === null ? 'The person cannot open a repository with this name.' : 'There is no command.', isError: true);

            return;
        }

        $seconds = min(AskSandboxes::LONGEST_COMMAND_SECONDS, max(1, (int) ($this->input['timeout_seconds'] ?? 60)));
        $result = $sandboxes->run($person, $repository, $command, $seconds, (int) $message->review_number, $session->review_head_sha);

        if ($result === null) {
            $this->waitForSandbox($person, $message, $repository);

            return;
        }

        $message->addRepositories([$repository->id]);
        $tools->answer($session, $this->callId, $result['output'], $result['isError']);
    }

    private function waitForSandbox(User $person, AskMessage $message, Repository $repository): void
    {
        $isStarting = AskSandbox::query()->where('user_id', $person->id)->where('repository_id', $repository->id)->where('pull_request_number', (int) $message->review_number)->exists();
        $this->showWaiting($message, ($isStarting ? 'Starting a sandbox for ' : 'Waiting for a free sandbox for ') . $repository->slug);
        $this->release(self::ASK_AGAIN_SECONDS);
    }

    private function showWaiting(AskMessage $message, string $activity): void
    {
        if ($message->activity !== $activity) {
            $message->update(['activity' => mb_substr($activity, 0, 120)]);
            AskMessageChanged::dispatch($message);
        }
    }

    /** Claude always gets an answer, so it can tell the person what did not work. */
    public function failed(?Throwable $exception): void
    {
        $session = AskSession::query()->live()->find($this->sessionId);

        if ($session !== null) {
            app(AskTools::class)->answer($session, $this->callId, match ($this->tool) {
                AskTools::CONNECTION_CALL => 'The connection did not answer.',
                AskTools::SHOW_PICTURE => 'The picture could not be made. Answer without it.',
                AskTools::OPEN_ATTACHMENT => 'The file could not be opened. Tell the person.',
                default => 'No sandbox could start for this. Tell the person that Yak could not read the code now.',
            }, isError: true);
        }
    }
}
