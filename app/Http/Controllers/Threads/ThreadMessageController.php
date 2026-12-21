<?php

namespace App\Http\Controllers\Threads;

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\TurnMessageKind;
use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\SendThreadMessageRequest;
use App\Jobs\Threads\PrepareThreadTurnJob;
use App\Models\ActionRun;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Services\Automations\AutomationAttention;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use App\Support\AttachmentNumbering;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ThreadMessageController extends Controller
{
    public function store(SendThreadMessageRequest $request, Thread $thread, ThreadMessageSender $sender, ThreadAccess $access): RedirectResponse|JsonResponse
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);

        $user = $request->user();

        if (! $access->canDrive($user, $thread)) {
            return $this->refuse($request, 'You cannot send messages to this thread.');
        }

        $taskId = $thread->headTask()?->id;
        $input = new ThreadMessageInput(
            AttachmentNumbering::claimForThread($thread, $request, (string) $request->validated('message')),
            $request->validated('model'),
            $request->validated('intent'),
            $request->validated('send_key'),
            $request->delivery(),
            fn (ThreadTurnMessage|PendingSteeringMessage $message) => $message instanceof ThreadTurnMessage
                ? TaskAttachment::storeFromRequest($request, ['yak_task_id' => $taskId, 'thread_turn_message_id' => $message->id])
                : TaskAttachment::storeFromRequest($request, ['pending_steering_message_id' => $message->id]),
            $request->acknowledgedPrivatePublish(),
            $request->validated('effort'),
            queueWithoutRepository: true,
            hasAttachments: $request->hasFile('attachments'),
            shownHoldIds: $request->shownHoldIds(),
        );

        try {
            $result = $sender->send($thread, $user ?? abort(401), $input);
        } catch (ThreadActionRefused $refusal) {
            return $this->refuse($request, $refusal->getMessage());
        }

        app(AutomationAttention::class)->attendedThread($user, $thread);

        if ($result->threadId !== null) {
            $continued = route('threads.show', $result->threadId);
            $notice = $result->threadId === $thread->public_id ? 'Sent. The work continues in a new thread shortly.' : 'Started a new thread continued from this one.';

            return $request->expectsJson()
                ? response()->json(['status' => 'sent', 'redirect' => $continued])
                : redirect()->to($continued)->with('success', $notice);
        }

        return $this->sent($request, $result->notice, $result->status);
    }

    /**
     * The page's send queue asks for JSON so a send survives navigation; a plain form post gets the redirect.
     */
    private function sent(Request $request, ?string $notice = null, string $status = 'sent'): RedirectResponse|JsonResponse
    {
        return $request->expectsJson() ? response()->json(array_filter(['status' => $status, 'notice' => $notice])) : back()->with('success', $notice ?? 'Message sent.');
    }

    private function refuse(Request $request, string $reason): RedirectResponse|JsonResponse
    {
        return $request->expectsJson() ? response()->json(['message' => $reason], 422) : back()->with('error', $reason);
    }

    public function stop(Request $request, Thread $thread, ThreadTurns $turns): RedirectResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);

        $turns->stop($thread, $request->user());

        return back()->with('success', 'Stopped.');
    }

    /**
     * Runs the preparation of a message that was recorded but not sent, as a new run of the same job.
     */
    public function retry(Thread $thread, ThreadAccess $access): JsonResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);
        abort_unless($access->canDrive(request()->user(), $thread), 403);

        $run = ThreadTurns::activeTurn($thread);

        if ($run === null || ! in_array($run->getAttribute('turn_state'), ThreadTurns::WAITING_STATES, true)) {
            return response()->json(['message' => 'This message is no longer waiting to be sent.'], 422);
        }

        ActionRuns::startAndDispatch($thread, PrepareThreadTurnJob::kindFor($run->id), request()->user(), fn (ActionRun $actionRun) => PrepareThreadTurnJob::dispatch($run->id, $actionRun->id));

        return response()->json(['status' => 'retrying']);
    }

    /**
     * Takes back a message that was recorded but not sent and answers with its text for the composer.
     */
    public function discard(Thread $thread, ThreadAccess $access, ThreadTurns $turns): JsonResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);
        abort_unless($access->canDrive(request()->user(), $thread), 403);

        $run = ThreadTurns::activeTurn($thread);

        if ($run === null || ! in_array($run->getAttribute('turn_state'), ThreadTurns::WAITING_STATES, true)) {
            return response()->json(['message' => 'This message is no longer waiting to be sent.'], 422);
        }

        $text = (string) ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->orderBy('id')->value('text');
        $turns->stop($thread, null, pausesQueue: false);

        return response()->json(['text' => $text]);
    }
}
