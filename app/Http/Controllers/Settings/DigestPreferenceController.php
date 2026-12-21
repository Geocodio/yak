<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateDigestPreferenceRequest;
use App\Models\DigestPreference;
use App\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * When and where a person gets the daily digest of their automations.
 */
class DigestPreferenceController extends Controller
{
    public function update(UpdateDigestPreferenceRequest $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $data = $request->validated();

        DigestPreference::query()->updateOrCreate(['user_id' => $user->id], $data);

        return back();
    }
}
