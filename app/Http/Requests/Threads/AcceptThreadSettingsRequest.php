<?php

namespace App\Http\Requests\Threads;

/**
 * "Accept change" on a thread the settings check stopped: the same people as "Reset settings", with the hash of the
 * content they saw, so an answer never accepts a change they did not read.
 */
class AcceptThreadSettingsRequest extends ResetThreadSettingsRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['hash' => ['required', 'string', 'max:64']];
    }
}
