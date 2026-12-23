<?php

namespace App\Channels\Email;

use App\Channels\RepositoryEntryReply;
use App\DataTransferObjects\TaskDescription;
use App\Enums\TaskMode;
use App\Http\Concerns\RecordsWebhookTelemetry;
use App\Http\Controllers\Controller;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendEmailAcknowledgmentJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\EmailMessage;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\ObservationRecorder;
use App\Services\RepoDetector;
use App\Services\ResponsiblePersonResolver;
use App\Services\TaskIntentClassification;
use App\Services\TaskLogger;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadTurns;
use App\Support\ChannelCard;
use App\Support\TaskPageUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Turns a forwarded email into a task. In order: the request must carry
 * the webhook's basic auth credentials; it must not be an automatic
 * message; the sender must be a Yak user's sign-in or confirmed address;
 * it must be addressed to Yak; the raw message must carry a valid DKIM
 * signature from its From domain, verified by Yak itself; and the message
 * must not be a duplicate, a reply in a thread that already made a task,
 * or over the sender's hourly limit.
 *
 * Every drop after authentication answers 200, so Postmark does not retry
 * it. Mail from unknown senders and automatic messages is dropped without
 * a reply, so spam to the inbound domain cannot make Yak send email. A
 * wrong address or a failed DKIM check from a Yak user's confirmed address
 * gets an email back to that address, at most once an hour.
 */
class WebhookController extends Controller
{
    use RecordsWebhookTelemetry;

    public const int TASKS_PER_USER_PER_HOUR = 30;

    public const int MAX_ATTACHMENTS = 20;

    /** A mail forwarded again within this many days is the same request. */
    public const int REPEATED_FORWARD_DAYS = 30;

    /** Images this small are signature logos and tracking pixels. */
    public const int MIN_IMAGE_BYTES = 10 * 1024;

    public function __construct(private readonly InputDriver $inputDriver) {}

    public function __invoke(Request $request): JsonResponse
    {
        $password = (string) config('yak.channels.email.webhook_password');

        abort_unless(
            $password !== '' && $request->getUser() === 'yak' && hash_equals($password, (string) $request->getPassword()),
            403,
        );

        return $this->recordWebhook('email', 'inbound', fn (): JsonResponse => $this->route($request));
    }

    private function route(Request $request): JsonResponse
    {
        $email = $this->inputDriver->parsePayload($request->all());

        if ($email === null) {
            return $this->dropped('malformed', null, 'An email arrived without a readable sender');
        }

        $describe = "An email from {$email->fromEmail} (\"" . Str::limit($email->subject, 80) . '")';

        if ($email->autoSubmitted) {
            return $this->dropped('auto_submitted', $email, "{$describe} was an automatic or bulk message");
        }

        // Look the sender up before verifying, so only mail that claims a
        // confirmed address ever reaches the DKIM verifier, and mail from
        // strangers is dropped without telling anyone.
        $user = User::findBySenderEmail($email->fromEmail);

        if ($user === null) {
            return $this->dropped('unknown_sender', $email, "{$describe} came from an address that is not a confirmed Yak sender");
        }

        // The DKIM check, the replies and the intent classification run in the job. The payload goes to disk
        // because it can carry many megabytes of attachments.
        $path = 'webhooks/email/' . Str::uuid() . '.json';
        Storage::disk('local')->put($path, (string) json_encode($request->all()));

        ProcessWebhookJob::dispatch(
            self::class,
            'processStored',
            [],
            [$path],
            'email-inbound:' . ($email->messageId ?? $path),
            ['channel' => 'email', 'event' => 'inbound'],
            isIdempotent: true,
        );

        return response()->json(['ok' => true, 'queued' => true]);
    }

    /** Runs the rest of an inbound email from the payload stored by the request. */
    public function processStored(Request $request, string $path): JsonResponse
    {
        $response = $this->handleStored($path);

        // The file stays while the job can still be retried: an exception above skips this line.
        Storage::disk('local')->delete($path);

        return $response;
    }

    /**
     * Removes the stored payload of a delivery whose job ended without finishing.
     *
     * @param  list<mixed>  $arguments
     */
    public function discardFailedDelivery(string $method, array $arguments): void
    {
        if ($method === 'processStored' && is_string($arguments[0] ?? null)) {
            Storage::disk('local')->delete($arguments[0]);
        }
    }

    private function handleStored(string $path): JsonResponse
    {
        $payload = json_decode((string) Storage::disk('local')->get($path), true);

        $email = $this->inputDriver->parsePayload(is_array($payload) ? $payload : []);

        if ($email === null) {
            return $this->dropped('malformed', null, 'An email arrived without a readable sender');
        }

        $describe = "An email from {$email->fromEmail} (\"" . Str::limit($email->subject, 80) . '")';
        $user = User::findBySenderEmail($email->fromEmail);

        if ($user === null) {
            return $this->dropped('unknown_sender', $email, "{$describe} came from an address that is not a confirmed Yak sender");
        }

        // The inbound domain routes every local part here, including the
        // no-reply address acknowledgments use. Only mail to Yak's own
        // address counts, which also stops loops with auto-responders.
        $inboundAddress = mb_strtolower(trim((string) config('yak.channels.email.inbound_address')));

        if (! in_array($inboundAddress, $email->recipients, true)) {
            $this->notifyWrongRecipient($email, $inboundAddress);

            return $this->dropped('wrong_recipient', $email, "{$describe} was not addressed to {$inboundAddress}");
        }

        if (! $this->senderVerified($email, $inboundAddress)) {
            app(DroppedEmailNotifier::class)->verificationFailed($email, $inboundAddress);

            return $this->dropped('dkim_failed', $email, "{$describe} failed sender verification (no valid DKIM signature from the sender's domain on a message addressed to Yak)");
        }

        if ($email->messageId !== null && EmailMessage::seen([$email->messageId])) {
            return $this->dropped('duplicate', $email, "{$describe} was already turned into a task");
        }

        if (EmailMessage::seen($email->threadMessageIds)) {
            return $this->dropped('thread_follow_up', $email, "{$describe} replied in a thread that already started a task");
        }

        $fingerprint = ForwardFingerprint::for($email, $user);

        // Two copies of one forward that arrive together take turns, so the second finds the thread of the first.
        if ($fingerprint === null) {
            return $this->startTasks($email, $user, null, $inboundAddress, $describe);
        }

        return Cache::lock("email-forward:{$fingerprint}", 60)->block(15, fn (): JsonResponse => $this->answerRepeatedForward($email, $user, $fingerprint, $inboundAddress) ?? $this->startTasks($email, $user, $fingerprint, $inboundAddress, $describe));
    }

    private function startTasks(InboundEmail $email, User $user, ?string $fingerprint, string $inboundAddress, string $describe): JsonResponse
    {
        $rateLimitKey = "email-tasks:{$user->id}";

        if (RateLimiter::tooManyAttempts($rateLimitKey, self::TASKS_PER_USER_PER_HOUR)) {
            return $this->dropped('rate_limited', $email, "{$describe} went over the limit of " . self::TASKS_PER_USER_PER_HOUR . ' email tasks per hour');
        }

        $tasks = $this->createTasks($email, $user, $fingerprint, $inboundAddress);

        if ($tasks === []) {
            return $this->dropped('repository_refused', $email, "{$describe} asked for a repository that the sender cannot open on GitHub");
        }

        // One slot per task, so a note naming several repositories counts
        // as several tasks. The forward that crosses the limit still
        // completes; the next one is dropped.
        foreach ($tasks as $task) {
            RateLimiter::hit($rateLimitKey, 3600);
        }

        SendEmailAcknowledgmentJob::dispatch(array_map(fn (YakTask $task): int => $task->id, $tasks));

        return response()->json([
            'ok' => true,
            'handled' => 'task_created',
            'task_id' => $tasks[0]->id,
            'task_ids' => array_map(fn (YakTask $task): int => $task->id, $tasks),
        ], 201);
    }

    /**
     * The same person forwarded the same mail again: nothing new starts. A new note joins the first
     * thread as the sender's queued message; otherwise the sender gets a link to the thread. Null
     * when the mail was not forwarded before, its thread is gone, or the sender can no longer see it.
     */
    private function answerRepeatedForward(InboundEmail $email, User $user, string $fingerprint, string $inboundAddress): ?JsonResponse
    {
        $earlier = EmailMessage::query()
            ->where('forward_fingerprint', $fingerprint)
            ->where('direction', EmailMessage::DIRECTION_INBOUND)
            ->where('created_at', '>=', now()->subDays(self::REPEATED_FORWARD_DAYS))
            ->oldest('id')
            ->first();
        $task = $earlier?->task;
        $thread = $task?->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        // A person who lost access to the thread starts a thread of their own: the answer names nothing of the old one.
        if ($earlier === null || $task === null || $thread === null || ! app(ThreadAccess::class)->canSee($user, $thread)) {
            return null;
        }

        $firstNote = (string) (json_decode((string) $task->context, true)['email']['instruction'] ?? '');
        $noteFingerprint = ForwardFingerprint::forNote($fingerprint, $email->instruction);
        $isNewNote = $email->instruction !== InboundEmail::DEFAULT_INSTRUCTION
            && ForwardFingerprint::normalize($email->instruction) !== ForwardFingerprint::normalize($firstNote)
            && ! EmailMessage::query()->where('forward_fingerprint', $noteFingerprint)->exists();

        // The id is recorded first, so a Postmark retry is a duplicate.
        if ($email->messageId !== null) {
            EmailMessage::create(['message_id' => $email->messageId, 'yak_task_id' => $task->id, 'direction' => EmailMessage::DIRECTION_INBOUND, 'forward_fingerprint' => $isNewNote ? $noteFingerprint : null]);
        }

        if ($isNewNote) {
            try {
                app(ThreadTurns::class)->steer($thread, $email->instruction, $user, null, null, 'thread', null, true);

                return response()->json(['ok' => true, 'handled' => 'forward_note_added', 'task_id' => $task->id]);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $url = TaskPageUrl::for($task);

        if ($url !== null) {
            app(DroppedEmailNotifier::class)->duplicateForward($email, $fingerprint, $url, $inboundAddress);
        }

        return $this->dropped('duplicate_forward', $email, "An email from {$email->fromEmail} (\"" . Str::limit($email->subject, 80) . '") was already forwarded by the same person');
    }

    /**
     * DKIM proves the sender wrote this email to the given address, which
     * also stops replay of mail a team member sent to someone else.
     */
    private function senderVerified(InboundEmail $email, string $address): bool
    {
        return ! (bool) config('yak.channels.email.require_dkim', true)
            || app(DkimVerifier::class)->verify($email->rawEmail, $email->fromEmail, $address);
    }

    /**
     * Mail reaches Yak through any address on its inbound domain. When the
     * sender proves they wrote to one of those, tell them the right one;
     * otherwise tell them verification failed.
     */
    private function notifyWrongRecipient(InboundEmail $email, string $inboundAddress): void
    {
        $domain = '@' . Str::afterLast($inboundAddress, '@');
        $sentTo = collect($email->recipients)->first(fn (string $recipient): bool => str_ends_with($recipient, $domain));

        if ($sentTo === null) {
            return;
        }

        if ($this->senderVerified($email, $sentTo)) {
            app(DroppedEmailNotifier::class)->wrongRecipient($email, $sentTo, $inboundAddress);
        } else {
            app(DroppedEmailNotifier::class)->verificationFailed($email, $inboundAddress);
        }
    }

    /**
     * @return list<YakTask> empty when the sender may not use the repository, who gets an email that says why
     */
    private function createTasks(InboundEmail $email, User $user, ?string $fingerprint, string $inboundAddress): array
    {
        $description = $this->inputDriver->describe($email);

        /** @var string $instruction */
        $instruction = $description->metadata['instruction'];
        $mode = $description->metadata['research_requested'] === true
            ? TaskMode::Research
            : app(TaskIntentClassification::class)->classify($instruction);

        // Route on the note alone: a long forwarded email can name many
        // repositories and would mislead the router.
        $detection = (new RepoDetector)->detect(new TaskDescription(
            title: $description->title,
            body: $instruction,
            channel: 'email',
            externalId: $description->externalId,
            repository: $description->repository,
            opensWithRepository: $description->opensWithRepository,
        ), $user);

        $refusal = RepositoryEntryReply::refusalFor($user, $detection);

        if ($refusal !== null) {
            app(DroppedEmailNotifier::class)->repositoryRefused($email, $refusal, $inboundAddress);

            return [];
        }

        if ($detection->isNamed) {
            $description = $description->withoutRepository();
            $instruction = $description->metadata['instruction'];
        }

        $context = json_encode(['email' => [
            'from' => $email->fromEmail,
            'subject' => $email->subject,
            'message_id' => $email->messageId,
            'original_sender' => $email->originalSender,
            'original_date' => $email->originalDate,
            'instruction' => $instruction,
        ]]);

        $base = [
            'source' => 'email',
            'description' => $description->body,
            'mode' => $mode->value,
            'context' => $context,
            'author_name' => $user->name,
            'started_by_user_id' => $user->id,
            'channel_card' => ChannelCard::email($email->fromEmail, $email->subject),
            'author_user_id' => $user->id,
        ];

        if ($detection->needsClarification) {
            $tasks = [YakTask::create([
                ...$base,
                ...$this->responsible($user, 'unknown'),
                'repo' => 'unknown',
                'external_id' => $description->externalId,
                'status' => 'awaiting_clarification',
                'clarification_options' => $detection->options->pluck('slug')->values()->all(),
                ...YakTask::clarificationDeadlines(),
            ])];
        } else {
            $slugs = $detection->resolved
                ? $detection->repositories->pluck('slug')->values()->all()
                : [$description->repository ?? 'unknown'];

            $tasks = array_values(array_map(fn (string $slug): YakTask => YakTask::create([
                ...$base,
                ...$this->responsible($user, $slug),
                'repo' => $slug,
                'external_id' => count($slugs) > 1 ? "{$description->externalId}-{$slug}" : $description->externalId,
            ]), $slugs));
        }

        // Record the Message-ID before anything that can fail, so a Postmark
        // retry after an error is a duplicate rather than a second task.
        if ($email->messageId !== null) {
            EmailMessage::create(['message_id' => $email->messageId, 'yak_task_id' => $tasks[0]->id, 'direction' => EmailMessage::DIRECTION_INBOUND, 'forward_fingerprint' => $fingerprint]);
        }

        foreach ($tasks as $task) {
            $this->storeAttachments($email, $task, $user);

            TaskLogger::info($task, 'Task created', ['source' => 'email', 'repo' => $task->repo, 'from' => $email->fromEmail]);

            if ($task->repo !== 'unknown') {
                app(AgentJobDispatcher::class)->dispatch($task, $mode === TaskMode::Research ? ResearchYakJob::class : RunYakJob::class);
            }

            ObservationRecorder::acted(
                source: 'email',
                kind: 'email.task_created',
                summary: "{$user->name} forwarded \"" . Str::limit($email->subject, 80) . "\"; opened task #{$task->id}.",
                repo: $task->repo,
                subject: $email->messageId,
                task: $task,
                metadata: ['subject' => Str::limit($email->subject, 80), 'from' => $user->name],
            );
        }

        return $tasks;
    }

    /**
     * @return array{responsible_name: ?string, responsible_user_id: ?int}
     */
    private function responsible(User $user, string $slug): array
    {
        $resolver = app(ResponsiblePersonResolver::class);

        return [
            'responsible_name' => $resolver->resolve(null, $user->name, $slug),
            'responsible_user_id' => $resolver->resolveUser(null, $user, $slug)?->id,
        ];
    }

    private function storeAttachments(InboundEmail $email, YakTask $task, User $user): void
    {
        $maxBytes = (int) config('yak.channels.email.max_attachment_bytes', 25 * 1024 * 1024);
        $stored = 0;
        $description = (string) $task->description;
        $imageNumber = 0;

        foreach ($email->attachments as $attachment) {
            $isImage = str_starts_with(strtolower($attachment['contentType']), 'image/');

            // A small image is a signature icon unless the text points at it.
            if ($isImage && $attachment['size'] < self::MIN_IMAGE_BYTES) {
                $probe = $description;

                if ($this->inlineReference($probe, $attachment, $imageNumber + 1) === null) {
                    continue;
                }
            }

            if ($attachment['size'] > $maxBytes || $stored >= self::MAX_ATTACHMENTS) {
                Log::channel('yak')->info('Email attachment skipped', [
                    'task_id' => $task->id,
                    'name' => $attachment['name'],
                    'size' => $attachment['size'],
                    'reason' => $attachment['size'] > $maxBytes ? 'too_large' : 'too_many',
                ]);

                continue;
            }

            // An image the text points at (by the client's `[image: name]` stand-in or its content id) is
            // numbered and named in the text where it stood; any other file stays a tile at the end.
            $reference = $isImage ? $this->inlineReference($description, $attachment, $imageNumber + 1) : null;
            $imageNumber += $reference === null ? 0 : 1;

            TaskAttachment::storeContent($attachment['name'], (string) base64_decode($attachment['content']), $attachment['contentType'], [
                'yak_task_id' => $task->id,
                'uploaded_by_user_id' => $user->id,
                'reference' => $reference,
            ]);
            $stored++;
        }

        if ($description !== (string) $task->description) {
            $task->update(['description' => $description]);
        }
    }

    /**
     * Replaces the text's stand-ins for the image with `[Image #n]` and returns the label, or null when the text names none.
     *
     * @param  array{name: string, contentId: ?string}  $attachment
     */
    private function inlineReference(string &$description, array $attachment, int $number): ?string
    {
        $patterns = ['/\[image:\s*' . preg_quote(trim($attachment['name']), '/') . '\s*\]/i'];

        if ($attachment['contentId'] !== null) {
            $contentId = preg_quote(trim($attachment['contentId'], '<> '), '/');
            $patterns[] = "/\\[(?:image:\\s*)?cid:{$contentId}\\s*\\]/i";
        }

        $label = "Image #{$number}";
        $replaced = 0;

        foreach ($patterns as $pattern) {
            $description = (string) preg_replace($pattern, "[{$label}]", $description, -1, $count);
            $replaced += $count;
        }

        return $replaced > 0 ? $label : null;
    }

    /**
     * Log and record why a message was ignored.
     */
    private function dropped(string $reason, ?InboundEmail $email, string $summary): JsonResponse
    {
        Log::channel('yak')->info('Email dropped', [
            'reason' => $reason,
            'from' => $email?->fromEmail,
            'message_id' => $email?->messageId,
        ]);

        ObservationRecorder::declined(
            source: 'email',
            kind: "email.{$reason}",
            summary: "{$summary}, so Yak took no action.",
            subject: $email->messageId ?? $email?->fromEmail,
            metadata: $email === null ? [] : ['subject' => Str::limit($email->subject, 80), 'from' => $email->fromEmail],
        );

        return response()->json(['ok' => true, 'skipped' => $reason]);
    }
}
