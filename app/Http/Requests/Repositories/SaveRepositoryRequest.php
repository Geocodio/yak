<?php

namespace App\Http\Requests\Repositories;

use App\Channels\Sentry\SentryPolicyRules;
use App\Models\Repository;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveRepositoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $repository = $this->route('repository');
        $repositoryId = $repository instanceof Repository ? $repository->id : null;

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'agent_instructions' => ['nullable', 'string', 'max:10000'],
            'git_url' => ['required', 'string', 'max:500', 'url:https'],
            'default_branch' => ['required', 'string', 'max:255'],
            'public_site_url' => ['nullable', 'url', 'max:255'],
            'is_active' => ['boolean'],
            'is_default' => ['boolean'],
            'default_responsible_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'ci_system' => ['required', 'string', Rule::in(['github_actions', 'drone', 'none'])],
            'sentry_projects' => ['nullable', 'array'],
            'sentry_projects.*' => ['nullable', 'string', 'max:255', 'distinct', fn (string $attribute, mixed $value, \Closure $fail) => $this->failWhenLinkedElsewhere($value, $repositoryId, $fail)],
            'sentry_policy' => ['nullable', 'array'],
            ...SentryPolicyRules::fields(nullable: true, prefix: 'sentry_policy.'),
            'pr_review_enabled' => ['boolean'],
            'apply_to_open_prs' => ['boolean'],
            'deployments_enabled' => ['boolean'],
            'preview_repair_enabled' => ['sometimes', 'boolean'],
            ...(config('yak.threads.app_notes') ? ['preview_notes_policy_rewrite_enabled' => ['sometimes', 'boolean']] : []),
            'path_excludes' => ['nullable', 'array'],
            'path_excludes.*' => ['string', 'regex:#^[A-Za-z0-9_./*?\-]+$#'],
            'selected_github_repo' => ['nullable', 'string', 'max:255', 'regex:#^(?!\.\.?/)[A-Za-z0-9_.-]+/(?!\.\.?$)[A-Za-z0-9_.-]+$#'],
            'selected_github_repo_id' => ['nullable', 'integer'],
            'thread' => ['nullable', 'string', 'max:64'],

            // Preview manifest, submitted from the Previews section.
            'manifest' => ['sometimes', 'nullable', 'array'],
            'manifest.port' => ['required_with:manifest', 'integer', 'min:1', 'max:65535'],
            'manifest.health_probe_path' => ['required_with:manifest', 'string', 'starts_with:/'],
            'manifest.cold_start' => ['nullable', 'string'],
            'manifest.checkout_refresh' => ['nullable', 'string'],
            'manifest.wake_timeout_seconds' => ['integer', 'min:1'],
        ];

        if ($repository instanceof Repository) {
            // Keys inside `manifest` keep their own required_with rules, so a partial block fails.
            $isNested = fn (string $field): bool => str_starts_with($field, 'manifest.');
            $rules = array_map(
                fn (array $fieldRules): array => in_array('sometimes', $fieldRules, true) ? $fieldRules : ['sometimes', ...$fieldRules],
                array_filter($rules, fn (string $field): bool => ! $isNested($field), ARRAY_FILTER_USE_KEY),
            ) + array_filter($rules, $isNested, ARRAY_FILTER_USE_KEY);
            $rules['slug'] = ['sometimes', 'required', 'string', 'max:255', Rule::unique('repositories', 'slug')->ignore($repositoryId), Rule::unique('repository_slug_aliases', 'slug')->where(fn ($query) => $query->where('repository_id', '!=', $repositoryId))];
            $rules['path'] = ['sometimes', 'required', 'string', 'max:500', 'starts_with:/'];
        }

        return $rules;
    }

    private function failWhenLinkedElsewhere(mixed $slug, ?int $repositoryId, \Closure $fail): void
    {
        $other = Repository::forSentryProject((string) $slug)
            ->when($repositoryId !== null, fn ($query) => $query->where('id', '!=', $repositoryId))
            ->first();

        if ($other !== null) {
            $fail("\"{$slug}\" is already linked to {$other->name}.");
        }
    }
}
