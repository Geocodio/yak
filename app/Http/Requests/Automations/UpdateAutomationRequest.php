<?php

namespace App\Http\Requests\Automations;

use App\Models\Automation;
use App\Services\Threads\PublicRepos\RepositoryMix;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateAutomationRequest extends FormRequest
{
    use ValidatesAutomationCard;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return $this->cardRules();
    }

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [$this->cardChecks(), function (Validator $validator): void {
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
}
