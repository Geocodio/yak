<?php

namespace App\Http\Controllers;

use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Http\Requests\Ask\StartAskThreadRequest;
use App\Http\Resources\AskMessageData;
use App\Models\User;
use App\Services\Ask\AskConversation;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Starts a normal thread from the conversation. Its readers see the title and the description, and nothing else of the
 * conversation. The conversation keeps a line about it.
 */
class AskThreadController extends Controller
{
    public function __invoke(StartAskThreadRequest $request, #[CurrentUser] User $person, ThreadStarter $threads, AskConversation $conversation): JsonResponse
    {
        $key = $request->string('send_key')->toString();
        $messageId = $request->validated('message_id');

        // Two clicks, or two windows, start one thread.
        $message = Cache::lock("ask-thread:{$person->id}", 30)->block(10, function () use ($request, $person, $threads, $conversation, $key, $messageId) {
            $message = $messageId === null ? $conversation->startedBy($person, $key) : $person->askMessages()->findOrFail((int) $messageId);

            if ($message?->thread !== null) {
                return $message;
            }

            try {
                $thread = $threads->start(
                    $person,
                    $request->string('repo')->toString(),
                    TaskMode::from($request->string('mode')->toString()),
                    $request->string('description')->toString(),
                    null,
                    null,
                    sendKey: $key,
                    visibility: $person->default_thread_visibility,
                    isPublishConfirmed: $person->default_thread_visibility === ThreadVisibility::Private,
                    title: $request->string('title')->toString(),
                );
            } catch (ThreadAccountUnavailable $exception) {
                throw ValidationException::withMessages(['account' => $exception->getMessage()]);
            }

            return $conversation->keepThread($person, $thread, $message, $request->string('description')->toString());
        });

        return response()->json(['message' => AskMessageData::from($message->refresh())], 201);
    }
}
