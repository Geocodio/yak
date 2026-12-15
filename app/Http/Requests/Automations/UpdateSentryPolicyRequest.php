<?php

namespace App\Http\Requests\Automations;

use App\Channels\Sentry\SentryPolicyRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The Sentry policy that every repository follows unless it sets its own. Like the switch, only an admin changes it.
 */
class UpdateSentryPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return SentryPolicyRules::fields(nullable: false);
    }
}
