<?php

namespace App\Http\Requests\Settings;

use App\Enums\ClaudeAccountWork;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\Repository;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Routes kinds of work, each in one repository or in all of them, to Claude accounts. Admins route the work of the team;
 * `threads` is each person's own choice for the threads they start.
 */
class SaveClaudeAccountRouteRequest extends FormRequest
{
    public const string THREADS = 'threads';

    public function authorize(): bool
    {
        $isOnlyThreads = collect((array) $this->input('routes'))->every(fn (mixed $route): bool => is_array($route) && ($route['work'] ?? null) === self::THREADS);

        return $isOnlyThreads || ($this->user()?->can('routeTeamWork', ClaudeAccount::class) ?? false);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'routes' => ['required', 'array', 'max:1000'],
            'routes.*.repo' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== ClaudeAccountRoute::ALL_REPOSITORIES && ! Repository::query()->where('slug', $value)->exists()) {
                    $fail('Pick a repository that is on Yak.');
                }
            }],
            'routes.*.work' => ['required', Rule::in([self::THREADS, ...array_column(ClaudeAccountWork::cases(), 'value')])],
            'routes.*.claude_account_id' => ['present', 'nullable', 'integer', function (string $attribute, mixed $value, Closure $fail): void {
                $account = ClaudeAccount::query()->checked()->find((int) $value);

                if ($account === null || ! $account->isUsable() || (! $account->isSystem() && $account->owner_user_id !== $this->user()?->id)) {
                    $fail('Pick one of your own accounts or a shared account that works.');

                    return;
                }

                $route = (array) $this->input(Str::beforeLast($attribute, '.'));

                // A person without a default account gets the shared default, so no other shared one can be theirs everywhere.
                if (($route['repo'] ?? null) === ClaudeAccountRoute::ALL_REPOSITORIES && ($route['work'] ?? null) === self::THREADS && $account->isSystem() && ! $account->is_default) {
                    $fail('Pick one of your own accounts or the default shared account.');
                }
            }],
        ];
    }
}
