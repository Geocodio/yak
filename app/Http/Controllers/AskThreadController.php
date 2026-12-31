<?php

namespace App\Http\Controllers;

use App\Enums\TaskMode;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadTitleSource;
use App\Enums\ThreadVisibility;
use App\Http\Requests\Ask\StartAskThreadRequest;
use App\Http\Resources\AskMessageData;
use App\Models\AskPicture;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Ask\AskConversation;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadSharing;
use App\Services\Threads\ThreadStarter;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Starts a normal thread from the conversation. Its readers see the title and the description, and nothing else of the
 * conversation. The conversation keeps a line about it.
 */
class AskThreadController extends Controller
{
    public function __invoke(StartAskThreadRequest $request, #[CurrentUser] User $person, ThreadStarter $threads, AskConversation $conversation, ConnectionSensitivity $sensitivity, ThreadSharing $sharing): JsonResponse
    {
        $key = $request->string('send_key')->toString();
        $messageId = $request->validated('message_id');

        // Two clicks, or two windows, start one thread.
        $message = Cache::lock("ask-thread:{$person->id}", 30)->block(10, function () use ($request, $person, $threads, $conversation, $sensitivity, $sharing, $key, $messageId) {
            $message = $messageId === null ? $conversation->startedBy($person, $key) : $person->askMessages()->findOrFail((int) $messageId);
            $known = Thread::query()->withoutGlobalScopes()->where('created_by_user_id', $person->id)->where('send_key', $key)->first();

            // The answer of the first try can get lost, and the person can choose fewer readers before the next one.
            if ($known !== null && ! $known->isPrivate() && $request->enum('visibility', ThreadVisibility::class) === ThreadVisibility::Private) {
                $sharing->apply($known, $person, ThreadShareMode::OnlyMe);
            }

            if ($message?->thread !== null) {
                return $message;
            }

            // The first try can save the thread and then break, before the conversation has its line.
            if ($known !== null) {
                return $conversation->keepThread($person, $known, $message, $request->string('description')->toString());
            }

            $sensitive = $conversation->sensitiveConnections($person, $message, array_map(intval(...), $request->validated('pictures', [])));
            // Data of a sensitive connection makes a thread private, as a call in the thread itself does.
            $visibility = $sensitive->isNotEmpty() ? ThreadVisibility::Private : ($request->enum('visibility', ThreadVisibility::class) ?? $person->default_thread_visibility);
            $hasSeenTitle = $request->boolean('has_seen_title');
            $attachments = $this->attachFiles($request, $person)->concat($this->attachPictures($request, $person))->concat(TaskAttachment::storeFromRequest($request));

            try {
                $thread = $threads->start(
                    $person,
                    $request->string('repo')->toString(),
                    TaskMode::from($request->string('mode')->toString()),
                    $request->string('description')->toString(),
                    null,
                    null,
                    $attachments,
                    sendKey: $key,
                    visibility: $visibility,
                    isPublishConfirmed: $visibility === ThreadVisibility::Private && $sensitive->isEmpty(),
                    claim: function (YakTask $task) use ($hasSeenTitle, $sensitivity, $sensitive, $person): void {
                        $thread = $task->thread()->withoutGlobalScopes()->firstOrFail();

                        // A title that the person saw in the form stays. One cut from the text of the palette gets a better one.
                        if ($hasSeenTitle) {
                            $thread->update(['title_source' => ThreadTitleSource::Typed]);
                        }

                        $sensitivity->recordUses($thread, $sensitive, $person);
                    },
                    title: $request->string('title')->toString(),
                );
            } catch (ThreadAccountUnavailable $exception) {
                throw ValidationException::withMessages(['account' => $exception->getMessage()]);
            } finally {
                TaskAttachment::discard($attachments);
            }

            return $conversation->keepThread($person, $thread, $message, $request->string('description')->toString());
        });

        return response()->json(['message' => AskMessageData::from($message->refresh())], 201);
    }

    /**
     * Copies of the files the person ticked. The conversation keeps its own.
     *
     * @return Collection<int, TaskAttachment>
     */
    private function attachFiles(StartAskThreadRequest $request, User $person): Collection
    {
        /** @var list<int> $ids */
        $ids = $request->validated('files', []);
        $files = TaskAttachment::query()->whereIn('ask_message_id', $person->askMessages()->select('id'))->whereKey($ids)->get()->keyBy('id');

        return collect($ids)->map(function (int|string $id, int $index) use ($files, $request, $person): TaskAttachment {
            $contents = ($file = $files->get((int) $id)) === null ? null : Storage::disk('artifacts')->get($file->disk_path);

            if ($file === null || $contents === null) {
                throw ValidationException::withMessages(['files' => 'A file of the conversation is gone. Leave it out and try again.']);
            }

            return TaskAttachment::storeContent($file->original_name, $contents, $file->mime_type, ['reference' => $request->validated("file_refs.{$index}") ?? $file->reference, 'uploaded_by_user_id' => $person->id]);
        });
    }

    /**
     * The pictures the person ticked, as files of the first message. Their text names them in the same order.
     *
     * @return Collection<int, TaskAttachment>
     */
    private function attachPictures(StartAskThreadRequest $request, User $person): Collection
    {
        /** @var list<int> $ids */
        $ids = $request->validated('pictures', []);
        $pictures = AskPicture::query()->whereIn('ask_message_id', $person->askMessages()->select('id'))->whereKey($ids)->get()->keyBy('id');
        // By picture, because one that is gone must not move the labels of the others.
        $references = collect($ids)->mapWithKeys(fn (int|string $id, int $index): array => [(int) $id => $request->validated("picture_refs.{$index}")])->all();
        /** @var array<int, UploadedFile> $drawings */
        $drawings = $request->file('drawings', []);

        return collect($ids)->map(fn (int|string $id): ?AskPicture => $pictures->get((int) $id))->filter()->values()->map(function (AskPicture $picture, int $index) use ($drawings, $references, $person): TaskAttachment {
            $name = Str::slug($picture->title) ?: 'picture';
            $drawing = $picture->is_drawing ? ($drawings[$picture->id] ?? null) : null;
            $contents = $drawing === null ? $picture->contents() : (string) $drawing->get();
            [$extension, $type] = match (true) {
                ! $picture->is_drawing => ['webp', 'image/webp'],
                $drawing === null => ['svg', 'image/svg+xml'],
                default => ['png', 'image/png'],
            };

            return TaskAttachment::storeContent("{$name}.{$extension}", $contents, $type, ['reference' => $references[$picture->id] ?? 'Image #' . ($index + 1), 'uploaded_by_user_id' => $person->id]);
        });
    }
}
