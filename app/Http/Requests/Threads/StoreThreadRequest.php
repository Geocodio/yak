<?php

namespace App\Http\Requests\Threads;

use App\Enums\EffortLevel;
use App\Enums\RepositoryRole;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Models\Project;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreThreadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'repo' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (Repository::findBySlugOrAlias((string) $value)?->is_active !== true) {
                    $fail('The selected repo is invalid.');
                }
            }],
            'mode' => ['required', 'in:fix,research,idea'],
            // The work the thread continues. ExistingWorkResolver checks it with GitHub.
            'pull_request' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'branch' => ['nullable', 'string', 'max:255', 'prohibits:pull_request'],
            'repositories' => ['nullable', 'array', 'max:10'],
            'repositories.*.repo' => ['required', 'string', 'max:255', 'distinct', 'different:repo'],
            'repositories.*.role' => ['required', Rule::in([RepositoryRole::Changes->value, RepositoryRole::Context->value])],
            // A ticket says what to do, and a change on a pull request has a default request, so the person need not add anything.
            'description' => [
                ...match (true) {
                    $this->filled('linear_issue') => ['nullable'],
                    $this->filled('pull_request') && $this->input('mode') === 'fix' => ['nullable', 'min:3'],
                    default => ['required', 'min:3'],
                },
                'string',
                'max:10000',
            ],
            // A ticket of the person's own list. StoreThreadController checks it.
            'linear_issue' => ['nullable', 'string', 'regex:/^[A-Z][A-Z0-9]*-\d+$/'],
            'claude_account_id' => ['nullable', 'integer'],
            'model' => ['nullable', 'string', ClaudeModelCatalog::rule()],
            'effort' => ['nullable', Rule::enum(EffortLevel::class)],
            'visibility' => ['nullable', Rule::enum(ThreadVisibility::class)],
            'follows' => ['nullable', 'string', 'size:8', function (string $attribute, mixed $value, Closure $fail): void {
                $isClosedAndVisible = Thread::query()->visibleTo($this->user())->where('public_id', $value)->where('status', ThreadStatus::Closed)->exists();

                if (! $isClosedAndVisible) {
                    $fail('Only a closed thread that you can see can be followed up.');
                }
            }],
            'project' => ['nullable', 'string', 'size:8', 'exists:projects,public_id', function (string $attribute, mixed $value, Closure $fail): void {
                // Such a thread carries a private conversation forward, and a project is for the whole team.
                if (Thread::query()->visibleTo($this->user())->where('public_id', (string) $this->input('follows'))->first()?->isPrivate() === true) {
                    $fail('A thread that goes on from a private one stays private, so it cannot start in a project.');
                }
            }],
            // The idea that this thread builds, and the file of the text it starts from.
            'idea' => ['nullable', 'string', 'max:16'],
            'idea_request' => ['nullable', 'required_with:idea', 'string', 'max:255', 'regex:/^build(-[a-z0-9-]+)?\.md$/'],
            'idea_request_version' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            ...TaskAttachment::rules(),
        ];
    }

    /**
     * The project the thread starts in: the picked one, else the one of the team thread it goes on from. Everyone on the
     * team sees the threads of a project, so a thread that starts as private never gets one that nobody picked.
     */
    public function project(?Thread $follows, ThreadVisibility $visibility): ?Project
    {
        $picked = $this->validated('project');

        return match (true) {
            $picked !== null => Project::query()->where('public_id', $picked)->first(),
            $this->has('project') || $follows === null || $follows->isPrivate() || $visibility === ThreadVisibility::Private => null,
            default => $follows->currentProject(),
        };
    }

    public function isIdea(): bool
    {
        return $this->input('mode') === 'idea';
    }

    protected function prepareForValidation(): void
    {
        // An idea starts in the empty workspace, whatever the form still holds from another mode.
        if ($this->isIdea()) {
            $this->merge(['repo' => Repository::workspace()->slug, 'repositories' => [], 'pull_request' => null, 'branch' => null, 'linear_issue' => null]);
        }

        $repository = Repository::findBySlugOrAlias((string) $this->input('repo'));

        if ($repository !== null) {
            $this->merge(['repo' => $repository->slug]);
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [...TaskAttachment::messages(), 'project.exists' => 'That project does not exist any more. Pick another one.'];
    }
}
