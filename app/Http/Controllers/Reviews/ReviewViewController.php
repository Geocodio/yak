<?php

namespace App\Http\Controllers\Reviews;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reviews\SaveReviewViewRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** A person's saved views of the Reviews list. */
class ReviewViewController extends Controller
{
    public function store(SaveReviewViewRequest $request): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        $user->forceFill(['review_list_views' => [...$user->review_list_views ?? [], ['id' => (string) Str::ulid(), ...$request->viewAttributes()]]])->save();

        return back();
    }

    public function destroy(Request $request, string $view): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        $user->forceFill(['review_list_views' => array_values(array_filter($user->review_list_views ?? [], fn (array $saved): bool => $saved['id'] !== $view))])->save();

        return back();
    }
}
