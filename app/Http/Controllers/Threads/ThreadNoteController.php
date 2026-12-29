<?php

namespace App\Http\Controllers\Threads;

use App\Enums\NoteSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\SendThreadNotesRequest;
use App\Http\Requests\Threads\StoreThreadNoteRequest;
use App\Http\Requests\Threads\UpdateThreadNoteRequest;
use App\Http\Resources\ThreadNotesData;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Services\Threads\Notes\ThreadNotes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ThreadNoteController extends Controller
{
    public function index(Request $request, Thread $thread): JsonResponse
    {
        return response()->json(ThreadNotesData::for($thread, $request->user() ?? abort(401)));
    }

    public function store(StoreThreadNoteRequest $request, Thread $thread, ThreadNotes $notes): JsonResponse
    {
        $user = $request->user() ?? abort(401);

        $note = $notes->add($thread, $user, (string) $request->validated('body'), NoteSurface::from((string) $request->validated('surface')), $request->validated('anchor'), array_values($request->file('attachments', [])));

        return response()->json(['note' => ThreadNotesData::itemFor($thread, $note, $user)], 201);
    }

    public function send(SendThreadNotesRequest $request, Thread $thread, ThreadNotes $notes): JsonResponse
    {
        return response()->json($notes->send($thread, $request->user() ?? abort(401), (string) $request->validated('send_key'))->toArray());
    }

    public function sendNow(SendThreadNotesRequest $request, Thread $thread, ThreadNote $note, ThreadNotes $notes): JsonResponse
    {
        return response()->json($notes->send($thread, $request->user() ?? abort(401), (string) $request->validated('send_key'), [$note->id])->toArray());
    }

    public function update(UpdateThreadNoteRequest $request, Thread $thread, ThreadNote $note, ThreadNotes $notes): JsonResponse
    {
        $user = $request->user() ?? abort(401);

        $updated = $notes->update($note, $user, (string) $request->validated('body'));

        return response()->json(['note' => ThreadNotesData::itemFor($thread, $updated->refresh(), $user)]);
    }

    public function restore(Request $request, Thread $thread, int $noteId, ThreadNotes $notes): JsonResponse
    {
        $user = $request->user() ?? abort(401);

        return response()->json(['note' => ThreadNotesData::itemFor($thread, $notes->restore($thread, $noteId, $user), $user)], 201);
    }

    public function destroy(Request $request, Thread $thread, ThreadNote $note, ThreadNotes $notes): Response
    {
        $notes->remove($note, $request->user() ?? abort(401));

        return response()->noContent();
    }
}
