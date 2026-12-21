<?php

namespace App\Http\Controllers\Threads;

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ThreadAllowanceController extends Controller
{
    /**
     * Ends an allowance and tells Claude. Removing one that is already gone says nothing more.
     */
    public function destroy(Request $request, Thread $thread, ThreadAllowance $allowance, ThreadMessageSender $sender, ThreadEventPublisher $events): Response
    {
        $user = $request->user() ?? abort(401);

        abort_unless($allowance->thread_id === $thread->id && Gate::allows('view', $thread), 404);
        abort_unless(HoldAnswerers::canAnswer($thread, $user), 403);

        $removed = ThreadAllowance::query()->whereKey($allowance->id)->active()->update(['removed_at' => now(), 'removed_by_user_id' => $user->id]);

        if ($removed === 1) {
            try {
                $sender->send($thread, $user, new ThreadMessageInput('You may no longer ' . ThreadAllowance::phrase($allowance->scope) . '.', null, 'allowed_list', null, MessageDelivery::Steer, null, isHoldAnswer: true));
            } catch (\Throwable $failure) {
                ThreadAllowance::query()->whereKey($allowance->id)->update(['removed_at' => null, 'removed_by_user_id' => null]);

                throw $failure;
            }

            // Everyone on the page reloads the list.
            $events->append($thread->id, 'allowances.removed', ['id' => $allowance->public_id]);
        }

        return response()->noContent();
    }
}
