<?php

namespace App\Http\Controllers\Settings;

use App\DataTransferObjects\Look;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateLookRequest;
use App\Http\Resources\LookData;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The signed-in person's look: their theme, font and light or dark. A save answers with the finished values of the new
 * look and of the one before it, so the page can show either without another request.
 */
class LookController extends Controller
{
    public function edit(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        // `saved` is the stored look, also on a page opened with `?look=classic`.
        return Inertia::render('Settings/Look', ['saved' => LookData::from($user->currentLook()), ...LookData::options()]);
    }

    public function update(UpdateLookRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->saved($user->changeLook($request->validated()));
    }

    public function destroy(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->saved($user->resetLook());
    }

    /**
     * @param  array{previous: Look, look: Look}  $change
     */
    private function saved(array $change): JsonResponse
    {
        return response()->json(['look' => LookData::from($change['look']), 'previous' => LookData::from($change['previous'])]);
    }
}
