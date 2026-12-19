<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\DigestPreference;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * When and where a person gets the daily digest of their automations.
 */
class DigestPreferenceController extends Controller
{
    public function update(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $data = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'send_at' => ['required', 'date_format:H:i'],
            'timezone' => ['nullable', 'timezone:all'],
            'channel' => ['required', Rule::in(['yak', 'slack', 'email'])],
        ]);

        DigestPreference::query()->updateOrCreate(['user_id' => $user->id], $data);

        return back();
    }
}
