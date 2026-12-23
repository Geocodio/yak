<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateThreadListPreferencesRequest;
use App\Models\User;
use App\Support\ListArrangement;
use Illuminate\Http\Response;

/**
 * Saves how the signed-in person's sidebar thread list is grouped and ordered, what its rows show, and which groups are folded.
 */
class ThreadListPreferenceController extends Controller
{
    public function __invoke(UpdateThreadListPreferencesRequest $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $attributes = [];

        if ($request->has('grouping')) {
            $attributes['thread_list_grouping'] = $request->string('grouping')->toString();
        }

        if ($request->has('collapsed')) {
            $attributes['thread_list_collapsed'] = array_values(array_unique($request->validated('collapsed')));
        }

        $arrangement = $request->safe()->only(['subgroup', 'order', 'details']);

        if ($arrangement !== []) {
            ListArrangement::save($user, 'threads', $arrangement, isPatch: true);
        }

        $user->forceFill($attributes)->save();

        return response()->noContent();
    }
}
