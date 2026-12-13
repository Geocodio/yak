<?php

namespace App\Http\Controllers\Threads\Stack;

use App\Http\Controllers\Controller;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Http\Resources\StackData;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The Stack panel's data, from the parent's page or any child's page.
 */
class StackShowController extends Controller
{
    public function __invoke(Request $request, Thread $thread): JsonResponse
    {
        $viewer = $request->user();

        // A hidden thread answers exactly like a missing one.
        abort_unless($viewer !== null && Gate::allows('view', $thread), 404);

        return response()->json([
            ...StackData::for($thread, $viewer),
            'boardStates' => $thread->isChild() ? (object) $this->boardStates($thread->rootThread(), $viewer) : null,
        ]);
    }

    /**
     * The state of every sub-thread in the words of the board, for the tabs between siblings.
     *
     * @return array<string, array{state: string, text: string, takenOver: ?string}>
     */
    private function boardStates(Thread $root, User $viewer): array
    {
        $states = [];

        foreach (ThreadBoardData::for($root, $viewer)['rows'] ?? [] as $row) {
            if ($row['threadId'] !== null) {
                $states[$row['threadId']] = ['state' => $row['state'], 'text' => $row['stateText'], 'takenOver' => $row['takenOver']];
            }
        }

        return $states;
    }
}
