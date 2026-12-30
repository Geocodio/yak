<?php

namespace App\Http\Requests\Settings;

use App\Models\DatasetLogin;
use App\Services\Datasets\DatasetSecrets;
use App\Services\RepositoryConfigParser;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new login, or a new value for a saved one. The field is called `secret`, which Laravel never puts into the session.
 */
class SaveDatasetLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /** A name that the server has a value for may come without one: Yak then saves the server's value. */
    protected function prepareForValidation(): void
    {
        if ($this->isMethod('post') && ! $this->filled('secret') && is_string($this->input('name'))) {
            $this->merge(['secret' => DatasetSecrets::serverValue($this->input('name'))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = ['secret' => ['required', 'string', 'max:10000', 'not_regex:/[\r\n\0]/']];

        return $this->isMethod('post')
            ? ['name' => ['required', 'string', 'regex:' . RepositoryConfigParser::SECRET_NAME, Rule::unique(DatasetLogin::class)], ...$rules]
            : $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the name that the config uses.',
            'name.regex' => 'Use capital letters, digits and underscores, starting with a letter. YAK_ and names such as PATH are taken.',
            'name.unique' => 'A login with this name exists. Edit that one.',
            'secret.required' => 'Enter a value.',
            'secret.max' => 'The value is too long. Yak keeps at most 10,000 characters.',
            'secret.not_regex' => 'The value must be one line.',
        ];
    }
}
