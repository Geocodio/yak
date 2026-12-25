<?php

namespace App\Http\Controllers\Ideas;

use App\Enums\IdeaState;
use App\Http\Controllers\Controller;
use App\Http\Resources\IdeaData;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadIdeas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class IdeaController extends Controller
{
    private const int PER_PAGE = 24;

    /** shortcut: the list of ideas let go shows the newest ones only; page it once people let more go. */
    private const int LET_GO_LIMIT = 100;

    public function __invoke(Request $request, ThreadIdeas $ideas): Response
    {
        /** @var User $viewer */
        $viewer = $request->user();
        // The ideas that grow, the latest activity first, and then those that rest.
        $page = fn () => $ideas->visibleTo($viewer)
            ->where(fn (Builder $query) => $query->ideaIn(IdeaState::Growing)->orWhere(fn (Builder $resting) => $resting->ideaIn(IdeaState::Resting)))
            ->orderByRaw('case when idea_rested_at is null then 0 else 1 end')
            ->orderByRaw('coalesce(last_activity_at, created_at) desc')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return Inertia::render('Ideas/Index', [
            'awake' => fn (): array => IdeaData::list($ideas->visibleTo($viewer)->ideaIn(IdeaState::Awake)->orderBy('idea_wakes_at')->orderBy('id')->get(), $viewer),
            'ideas' => function () use ($page, $viewer) {
                $list = $page();
                $cards = array_column(IdeaData::list($list->getCollection(), $viewer), null, 'id');

                return Inertia::scroll($list->through(fn (Thread $idea): array => $cards[$idea->public_id]))->matchOn('data.id');
            },
            'letGoCount' => fn (): int => $ideas->visibleTo($viewer)->ideaIn(IdeaState::LetGo)->count(),
            'letGo' => Inertia::optional(fn (): array => IdeaData::list($ideas->visibleTo($viewer)->ideaIn(IdeaState::LetGo)->orderByDesc('idea_let_go_at')->orderByDesc('id')->limit(self::LET_GO_LIMIT)->get(), $viewer)),
        ]);
    }
}
