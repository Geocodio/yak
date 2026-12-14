<?php

namespace App\Http\Requests\Threads;

use App\Enums\RepositoryRole;
use App\Models\Thread;
use App\Services\Threads\PublicRepos\RepositoryMix;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateThreadRepositoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $thread = $this->route('thread');

        // A hidden thread answers exactly like a missing one.
        abort_unless($thread instanceof Thread && Gate::allows('view', $thread), 404);

        return Gate::allows('drive', $thread);
    }

    /**
     * A limited thread works in one repository, so no repository of it changes role.
     *
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $thread = $this->route('thread');

            if ($thread instanceof Thread && $thread->hasPublicRepoLimits()) {
                $validator->errors()->add('role', RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS);
            }
        }];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return ['role' => ['required', Rule::in([RepositoryRole::Changes->value, RepositoryRole::Context->value])]];
    }
}
