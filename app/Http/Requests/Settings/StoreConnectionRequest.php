<?php

namespace App\Http\Requests\Settings;

use App\Enums\ConnectionAccess;
use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60', Rule::unique('connections', 'name')->withoutTrashed()],
            'description' => ['nullable', 'string', 'max:255'],
            'url' => ['required', 'string', 'url:https', 'max:500'],
            'auth' => ['required', Rule::enum(ConnectionAuth::class)],
            'account_mode' => ['required', Rule::enum(ConnectionAccountMode::class)],
            'access' => ['required', Rule::enum(ConnectionAccess::class)],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['integer', Rule::exists('users', 'id')],
            'is_sensitive' => ['required', 'boolean'],
            'token' => ['nullable', 'string', 'max:4000', Rule::requiredIf(fn (): bool => $this->input('auth') === 'token')],
            'oauth_client_id' => ['nullable', 'string', 'max:255'],
            'oauth_client_secret' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Give it a name.',
            'name.unique' => 'Another connection has this name.',
            'url.required' => 'Paste the address of the MCP server.',
            'url.url' => 'Use a full address that starts with https://.',
            'token.required' => 'Paste the token of the service.',
        ];
    }
}
