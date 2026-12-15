<?php

namespace App\Http\Requests\Threads;

use App\Models\Thread;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Acting on the card of a repository Yak cannot reach: whoever takes part in the thread may ask for it or check again.
 */
class ThreadRepositoryAccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        $thread = $this->route('thread');

        // A hidden thread answers exactly like a missing one.
        abort_unless($thread instanceof Thread && Gate::allows('view', $thread), 404);

        return Gate::allows('drive', $thread);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return ['repo' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+\/[A-Za-z0-9._-]+$/']];
    }
}
