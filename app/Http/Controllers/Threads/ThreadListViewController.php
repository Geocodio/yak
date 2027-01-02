<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\SaveThreadListViewRequest;
use App\Models\ThreadListView;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Saved views of the sidebar thread list. A view is its maker's until shared; anyone it shows to can change or
 * delete a shared view, and only its maker can stop sharing it.
 */
class ThreadListViewController extends Controller
{
    public function store(SaveThreadListViewRequest $request): RedirectResponse
    {
        ThreadListView::query()->create([
            'sources' => [],
            'starters' => [],
            'repos' => [],
            ...$request->viewAttributes(),
            'user_id' => $this->viewer($request)->id,
        ]);

        return back();
    }

    public function update(SaveThreadListViewRequest $request, ThreadListView $view): RedirectResponse
    {
        $viewer = $this->viewer($request);
        abort_unless($view->isVisibleTo($viewer), 404);

        $attributes = $request->viewAttributes();
        $changesSharing = array_key_exists('is_shared', $attributes) && (bool) $attributes['is_shared'] !== $view->is_shared;
        abort_if($changesSharing && $view->user_id !== $viewer->id, 403, 'Only the person who made a view can change who sees it.');

        $view->update($attributes);

        return back();
    }

    public function destroy(Request $request, ThreadListView $view): RedirectResponse
    {
        abort_unless($view->isVisibleTo($this->viewer($request)), 404);

        $view->delete();

        return back();
    }

    /**
     * Hides a shared view for the signed-in person, or shows it again when it is hidden already.
     */
    public function toggleHidden(Request $request, ThreadListView $view): RedirectResponse
    {
        $viewer = $this->viewer($request);
        abort_unless($view->is_shared && $view->user_id !== $viewer->id && $view->isVisibleTo($viewer), 404);

        $view->hiddenBy()->toggle([$viewer->id]);

        return back();
    }

    private function viewer(Request $request): User
    {
        return $request->user() ?? abort(401);
    }
}
