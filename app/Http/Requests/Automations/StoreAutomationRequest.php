<?php

namespace App\Http\Requests\Automations;

use App\Services\Threads\PublicRepos\RepositoryMix;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Makes an automation, either from a sentence that Yak reads (`text`) or from the fields of a card (`name` and `prompt`
 * at least). It keeps the snake case names of the contract.
 */
class StoreAutomationRequest extends FormRequest
{
    use ValidatesAutomationCard;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (self::ALIASES as $snake => $camel) {
            if ($this->has($camel) && ! $this->has($snake)) {
                $this->merge([$snake => $this->input($camel)]);
            }
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = $this->cardRules();

        foreach (self::ALIASES as $snake => $camel) {
            $rules[$snake] = $rules[$camel];
            unset($rules[$camel]);
        }

        $rules['tell_user_ids.*'] = $rules['tellUserIds.*'];
        $rules['allowed_writes.*'] = $rules['allowedWrites.*'];
        unset($rules['tellUserIds.*'], $rules['allowedWrites.*']);

        $user = $this->user();

        return [
            ...$rules,
            'timezone' => ['nullable', 'string', 'max:100'],
            'text' => ['nullable', 'string', 'max:2000', 'required_without:prompt'],
            'name' => ['required_without:text', 'string', 'max:120'],
            'prompt' => ['required_without:text', 'string', 'max:20000'],
            'repository' => ['nullable', 'string', Rule::exists('repositories', 'slug')->where('is_active', true)->where('is_workspace', false)],
            'claude_account_id' => ['nullable', 'integer', Rule::exists('claude_accounts', 'id')->where(fn (Builder $accounts): Builder => $accounts->whereNull('owner_user_id')->when($this->boolean('is_private', true), fn (Builder $query): Builder => $query->orWhere('owner_user_id', $user?->id)))],
        ];
    }

    /**
     * @return list<\Closure>
     */
    public function after(): array
    {
        return [$this->cardChecks(), function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || $this->input('check') === null) {
                return;
            }

            // A check reads a connection, so the same refusal holds for every repository the card names.
            $repositories = array_values(array_filter([$this->input('repository'), ...(array) $this->input('repositories')], is_string(...)));

            foreach ($repositories === [] ? [null] : $repositories as $repository) {
                $refusal = app(RepositoryMix::class)->automationCheckRefusal($repository, true);

                if ($refusal !== null) {
                    $validator->errors()->add('check', $refusal);

                    return;
                }
            }
        }];
    }
}
