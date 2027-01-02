<?php

namespace App\Http\Requests\Threads;

use App\Services\Threads\Secrets\SecretHosts;
use App\Services\Threads\Secrets\SecretValue;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use InvalidArgumentException;

class ApproveThreadSecretRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'source' => ['required', 'in:paste,1password'],
            'value' => ['nullable', 'required_if:source,paste', 'string', 'max:' . SecretValue::MAX_LENGTH],
            'also' => ['array'],
            'also.*' => ['nullable', 'string', 'max:4096'],
            'item_id' => ['nullable', 'required_if:source,1password', 'string', 'regex:/^[a-z0-9]{1,64}$/i'],
            'field_id' => ['nullable', 'required_if:source,1password', 'string', 'max:128'],
            'hosts' => ['present', 'array', 'max:' . SecretHosts::MAX, function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    SecretHosts::clean((array) $value);
                } catch (InvalidArgumentException $invalid) {
                    $fail($invalid->getMessage());
                }
            }],
            'audience' => ['required', 'in:person,thread'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['value.required_if' => 'Paste the key first.', 'field_id.required_if' => 'Choose the field with the key.', 'item_id.required_if' => 'Choose an item.'];
    }
}
