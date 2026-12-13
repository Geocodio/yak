<?php

namespace App\Http\Requests\Settings;

use App\Enums\ConnectionAccess;
use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Admins change a connection. Any person who may use a personal-account connection may send `token` alone, which is
 * their own sign-in; the controller checks that.
 */
class UpdateConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $connection = $this->route('connection');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:60', Rule::unique('connections', 'name')->withoutTrashed()->ignore($connection)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'url' => ['sometimes', 'required', 'string', 'url:https', 'max:500'],
            'auth' => ['sometimes', Rule::enum(ConnectionAuth::class)],
            'account_mode' => ['sometimes', Rule::enum(ConnectionAccountMode::class)],
            'access' => ['sometimes', Rule::enum(ConnectionAccess::class)],
            'user_ids' => ['sometimes', 'array'],
            'user_ids.*' => ['integer', Rule::exists('users', 'id')],
            'is_sensitive' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'allowed_tools' => ['sometimes', 'array', 'max:200'],
            'allowed_tools.*' => ['string', 'max:120'],
            'token' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'oauth_client_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'oauth_client_secret' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return (new StoreConnectionRequest)->messages();
    }
}
