<?php

namespace App\Http\Requests\Automations;

use App\Enums\AutomationTrigger;
use App\Models\Automation;
use App\Services\Automations\AutomationSchedule;
use App\Services\Threads\PublicRepos\RepositoryMix;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateAutomationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:120'],
            'prompt' => ['sometimes', 'string', 'max:20000'],
            'trigger' => ['sometimes', Rule::enum(AutomationTrigger::class)],
            'schedule' => ['sometimes', 'nullable', 'array'],
            'schedule.every' => ['required_with:schedule', Rule::in(['hour', 'day', 'weekday', 'week', 'month'])],
            'schedule.at' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'schedule.daysOfWeek' => ['nullable', 'array', 'max:7'],
            'schedule.daysOfWeek.*' => ['integer', 'between:1,7'],
            'schedule.dayOfMonth' => ['nullable', 'integer', 'between:1,28'],
            'timezone' => ['sometimes', 'nullable', Rule::in(AutomationSchedule::timezones())],
            'check' => ['sometimes', 'nullable', 'array'],
            'check.connectionId' => ['required_with:check', 'integer'],
            'check.tool' => ['required_with:check', 'string', 'max:200'],
            'check.arguments' => ['nullable', 'array'],
            'check.path' => ['required_with:check', 'string', 'max:200'],
            'check.everyMinutes' => ['required_with:check', 'integer', 'between:15,1440'],
            'check.rule.kind' => ['required_with:check', Rule::in(['above', 'below', 'change'])],
            'check.rule.value' => ['required_with:check', 'numeric'],
            'check.rule.window' => ['nullable', 'integer', 'between:1,50'],
            'repository' => ['sometimes', 'nullable', 'string', Rule::exists('repositories', 'slug')->where('is_active', true)],
            'claudeAccountId' => ['sometimes', 'nullable', 'integer', 'exists:claude_accounts,id'],
            'isPrivate' => ['sometimes', 'boolean'],
            'model' => ['sometimes', 'nullable', 'string', 'max:100'],
            'effort' => ['sometimes', 'nullable', 'string', 'max:20'],
            'tellUserIds' => ['sometimes', 'array', 'max:50'],
            'tellUserIds.*' => ['integer', 'exists:users,id'],
            'allowedWrites' => ['sometimes', 'array', 'max:50'],
            'allowedWrites.*' => ['string', 'max:300'],
            'dailyLimit' => ['sometimes', 'integer', 'between:1,48'],
        ];
    }

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $automation = $this->route('automation');

            if (! $automation instanceof Automation || $validator->errors()->isNotEmpty()) {
                return;
            }

            $repository = $this->has('repository') ? $this->input('repository') : $automation->repository;
            $check = $this->has('check') ? $this->input('check') : $automation->check;
            $refusal = app(RepositoryMix::class)->automationCheckRefusal(is_string($repository) ? $repository : null, $check !== null);

            if ($refusal !== null) {
                $validator->errors()->add($this->has('check') ? 'check' : 'repository', $refusal);
            }
        }];
    }

    /**
     * @return array<string, mixed>
     */
    public function columns(): array
    {
        $map = ['claudeAccountId' => 'claude_account_id', 'isPrivate' => 'is_private', 'tellUserIds' => 'tell_user_ids', 'allowedWrites' => 'allowed_writes', 'dailyLimit' => 'daily_limit'];
        $columns = [];

        foreach ($this->validated() as $key => $value) {
            $columns[$map[$key] ?? $key] = $key === 'schedule' && $value !== null ? AutomationSchedule::normalize($value) : $value;
        }

        return $columns;
    }
}
