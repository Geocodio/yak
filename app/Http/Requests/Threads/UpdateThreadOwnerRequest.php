<?php

namespace App\Http\Requests\Threads;

use App\Models\Thread;
use App\Services\Threads\ThreadAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateThreadOwnerRequest extends FormRequest
{
    /**
     * A hidden thread answers like a missing one; a visible thread the user may not hand over is refused.
     */
    public function authorize(): bool
    {
        $thread = $this->route('thread');

        abort_unless($thread instanceof Thread && Gate::allows('view', $thread), 404);

        return app(ThreadAccess::class)->canAssignOwner($this->user(), $thread);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['user_id' => ['required', 'integer', 'exists:users,id']];
    }
}
