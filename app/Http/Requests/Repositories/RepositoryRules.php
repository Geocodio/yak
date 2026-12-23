<?php

namespace App\Http\Requests\Repositories;

use App\Models\Repository;
use Closure;
use Illuminate\Validation\Rule;

/**
 * The field rules that saving one repository and adding several share.
 */
final class RepositoryRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function fields(?int $repositoryId): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'default_branch' => ['required', 'string', 'max:255'],
            'ci_system' => ['required', 'string', Rule::in(['github_actions', 'drone', 'none'])],
            'sentry_projects' => ['nullable', 'array'],
            'sentry_projects.*' => ['nullable', 'string', 'max:255', 'distinct', fn (string $attribute, mixed $value, Closure $fail) => self::failWhenLinkedElsewhere($value, $repositoryId, $fail)],
            'selected_github_repo' => ['nullable', 'string', 'max:255', 'regex:#^(?!\.\.?/)[A-Za-z0-9_.-]+/(?!\.\.?$)[A-Za-z0-9_.-]+$#'],
            'selected_github_repo_id' => ['nullable', 'integer'],
        ];
    }

    private static function failWhenLinkedElsewhere(mixed $slug, ?int $repositoryId, Closure $fail): void
    {
        $other = Repository::query()->withoutVisibilityScope()->forSentryProject((string) $slug)
            ->when($repositoryId !== null, fn ($query) => $query->where('id', '!=', $repositoryId))
            ->first();

        if ($other !== null) {
            $name = Repository::query()->whereKey($other->id)->value('name') ?? 'another repository';
            $fail("\"{$slug}\" is already linked to {$name}.");
        }
    }
}
