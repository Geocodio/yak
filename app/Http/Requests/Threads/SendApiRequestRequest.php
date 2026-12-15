<?php

namespace App\Http\Requests\Threads;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use App\Models\Thread;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The shape of a send from the panel. The request itself (method, path, rows, body, key label) is checked by
 * `ApiRequestInput`, which answers in sentences for a person.
 */
class SendApiRequestRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $thread = $this->route('thread');

        return [
            'clientKey' => ['required', 'uuid'],
            'requestId' => ['nullable', 'string', Rule::exists('thread_api_requests', 'public_id')->where('thread_id', $thread instanceof Thread ? $thread->id : 0)],
            'app' => ['nullable', 'string', 'max:50'],
            'method' => ['required', 'string'],
            'path' => ['required', 'string'],
            'parameters' => ['nullable', 'array'],
            'headers' => ['nullable', 'array'],
            'body' => ['nullable', 'string'],
            'keyLabel' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['requestId.exists' => 'This request was deleted. Send it as a new request.'];
    }
}
