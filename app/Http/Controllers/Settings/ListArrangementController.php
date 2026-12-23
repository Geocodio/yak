<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateListArrangementRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

/**
 * Saves how the signed-in person groups a list page and which columns they hid.
 */
class ListArrangementController extends Controller
{
    public function __invoke(UpdateListArrangementRequest $request, string $list): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $user->forceFill(['list_arrangements' => [...($user->list_arrangements ?? []), $list => $request->validated()]])->save();

        return back();
    }
}
