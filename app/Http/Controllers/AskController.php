<?php

namespace App\Http\Controllers;

use App\Http\Requests\Ask\AskRequest;
use App\Http\Requests\Ask\MarkAskSeenRequest;
use App\Http\Resources\AskMessageData;
use App\Http\Resources\AskSetupData;
use App\Models\AskMessage;
use App\Models\AskPicture;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Services\Ask\AskConversation;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * A person's own conversation with Yak. Every query starts at the signed-in person, so a question of somebody else does
 * not exist here, for an admin too.
 */
class AskController extends Controller
{
    public function index(#[CurrentUser] User $person): JsonResponse
    {
        return response()->json([
            'messages' => AskMessageData::list($person->askMessages()->with(['pictures' => fn ($pictures) => $pictures->select(AskPicture::WITHOUT_BODY), 'attachments'])->oldest('id')->get()),
            'setup' => AskSetupData::for($person),
        ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(AskRequest $request, #[CurrentUser] User $person, AskConversation $conversation): JsonResponse
    {
        $message = $conversation->ask($person, $request->string('question')->toString(), $request->validated('page_path'), $request->validated('page_title'), $request->filled('instead_of') ? $request->integer('instead_of') : null, $request->validated('send_key'), fn (AskMessage $message) => TaskAttachment::storeFromRequest($request, ['context' => TaskAttachment::CONTEXT_ASK, 'ask_message_id' => $message->id]));

        return response()->json(['message' => AskMessageData::from($message)], 201);
    }

    public function seen(MarkAskSeenRequest $request, #[CurrentUser] User $person, AskConversation $conversation): Response
    {
        $conversation->markSeen($person, $request->integer('up_to'));

        return response()->noContent();
    }

    public function stop(int $message, #[CurrentUser] User $person, AskConversation $conversation): Response
    {
        /** @var AskMessage $asked */
        $asked = $person->askMessages()->findOrFail($message);
        $conversation->stop($asked);

        return response()->noContent();
    }
}
