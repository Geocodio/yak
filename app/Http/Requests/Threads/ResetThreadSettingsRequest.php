<?php

namespace App\Http\Requests\Threads;

use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\SettingsBaseline;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Reset settings" on a thread the settings check stopped: only a person who may answer its held steps may reset.
 */
class ResetThreadSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $thread = $this->route('thread');
        $user = $this->user();

        // A thread in its parent's sandbox is reset from the parent, which owns the sandbox.
        return $thread instanceof Thread && $user instanceof User && ! $thread->sharesParentSandbox() && HoldAnswerers::canAnswer($thread, $user);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [];
    }

    public function isStopped(): bool
    {
        $thread = $this->route('thread');

        return $thread instanceof Thread && SettingsBaseline::changedOnce($thread);
    }
}
