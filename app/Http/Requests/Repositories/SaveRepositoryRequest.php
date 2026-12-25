<?php

namespace App\Http\Requests\Repositories;

use App\Channels\Sentry\SentryPolicyRules;
use App\Models\Repository;
use App\Services\Repositories\InstallationRepositories;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaveRepositoryRequest extends FormRequest
{
    /** What reaches past the one repository: where requests without a repository land, and which Sentry project alerts it. */
    private const array YAK_ADMIN_FIELDS = ['is_default', 'sentry_projects', 'sentry_policy', 'slug', 'path'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * The repository to add, as GitHub last showed it to this person.
     *
     * @return array{id: int, full_name: string, permission: string, installation_id: ?int}
     */
    public function offered(): array
    {
        $fullName = $this->string('selected_github_repo')->toString();

        return app(InstallationRepositories::class)->offeredTo($this->user() ?? abort(401), $fullName)
            ?? throw ValidationException::withMessages(['selected_github_repo' => "Only somebody who administers {$fullName} on GitHub can add it."]);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $repository = $this->route('repository');
        $repositoryId = $repository instanceof Repository ? $repository->id : null;

        $rules = [
            ...RepositoryRules::fields($repositoryId),
            'agent_instructions' => ['nullable', 'string', 'max:10000'],
            'git_url' => ['required', 'string', 'max:500', 'url:https', fn (string $attribute, mixed $value, Closure $fail) => $this->failWhenAnotherRepository((string) $value, $repository instanceof Repository ? $repository : null, $fail)],
            'public_site_url' => ['nullable', 'url', 'max:255'],
            'is_active' => ['boolean'],
            'is_default' => ['boolean'],
            'default_responsible_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'sentry_policy' => ['nullable', 'array'],
            ...SentryPolicyRules::fields(nullable: true, prefix: 'sentry_policy.'),
            'pr_review_enabled' => ['boolean'],
            'apply_to_open_prs' => ['boolean'],
            'deployments_enabled' => ['boolean'],
            'preview_repair_enabled' => ['sometimes', 'boolean'],
            ...(config('yak.threads.app_notes') ? ['preview_notes_policy_rewrite_enabled' => ['sometimes', 'boolean']] : []),
            'path_excludes' => ['nullable', 'array'],
            'path_excludes.*' => ['string', 'regex:#^[A-Za-z0-9_./*?\-]+$#'],
            'thread' => ['nullable', 'string', 'max:64'],

            // Preview manifest, submitted from the Previews section.
            'manifest' => ['sometimes', 'nullable', 'array'],
            'manifest.port' => ['required_with:manifest', 'integer', 'min:1', 'max:65535'],
            'manifest.health_probe_path' => ['required_with:manifest', 'string', 'starts_with:/'],
            'manifest.cold_start' => ['nullable', 'string'],
            'manifest.checkout_refresh' => ['nullable', 'string'],
            'manifest.wake_timeout_seconds' => ['integer', 'min:1'],
        ];

        if (! $repository instanceof Repository) {
            array_unshift($rules['selected_github_repo'], 'required');
        }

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

        // Without a rule a field never reaches the validated values, wherever in the request it came from. The page shows
        // these read-only to anyone but a Yak admin, so a save leaves them as they are.
        return $this->user()?->isAdmin() === true ? $rules : array_filter(
            $rules,
            fn (string $field): bool => ! in_array(explode('.', $field)[0], self::YAK_ADMIN_FIELDS, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Yak clones with its own GitHub access. An address of another repository would show the code of that one to people
     * who cannot open it.
     */
    private function failWhenAnotherRepository(string $url, ?Repository $repository, Closure $fail): void
    {
        $fullName = $repository === null ? $this->string('selected_github_repo')->toString() : $repository->github_full_name;

        if ($url !== $repository?->git_url && preg_match('#^https://github\.com/' . preg_quote($fullName, '#') . '(\.git)?/?$#i', $url) !== 1) {
            $fail("The address must be the one of {$fullName} on GitHub.");
        }
    }
}
