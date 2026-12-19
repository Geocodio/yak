<?php

namespace App\Http\Requests\Settings;

use App\Models\User;
use App\Services\Settings\AgentsMd;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAgentsMdRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ($this->route('scope') !== 'team' || $this->user()->isAdmin());
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'text' => ['present', 'nullable', 'string', 'max:' . AgentsMd::MAX_LENGTH],
            'editedAt' => ['present', 'nullable', 'string'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['text.max' => 'This file is too long. It can hold ' . number_format(AgentsMd::MAX_LENGTH) . ' characters.'];
    }

    /**
     * A save from a page that shows an older version would silently undo the newer one.
     *
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var User $user */
                $user = $this->user();
                $files = app(AgentsMd::class);
                $current = $this->route('scope') === 'team' ? $files->team() : $files->of($user);

                if ($this->input('editedAt') !== $current['editedAt']) {
                    $validator->errors()->add('text', 'This file was changed since you opened it. Copy your text, then reload the page.');
                }
            },
        ];
    }
}
