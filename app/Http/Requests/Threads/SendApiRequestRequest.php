<?php

namespace App\Http\Requests\Threads;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The shape of a send from the panel. The request itself (method, path, rows, body, key label) is checked by
 * `ApiRequestInput`, which answers in sentences for a person.
 */
class SendApiRequestRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /** An empty request id means none; the other fields are sent as typed. */
    protected function prepareForValidation(): void
    {
        if ($this->input('requestId') === '') {
            $this->merge(['requestId' => null]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $thread = $this->route('thread');

        return [
            'clientKey' => ['required', 'uuid'],
            'requestId' => ['nullable', 'string', Rule::exists('thread_api_requests', 'public_id')->where('thread_id', $thread instanceof Thread ? $thread->id : 0)->where('is_kept', true)],
            'app' => ['nullable', 'string', 'max:50', fn (string $attribute, mixed $value, Closure $fail) => $this->isKnownApp($thread, $value) ? null : $fail('This app is not in the preview settings of this branch.')],
            'method' => ['required', 'string'],
            'path' => ['required', 'string'],
            'parameters' => ['nullable', 'array'],
            'headers' => ['nullable', 'array'],
            'body' => ['nullable', 'string'],
            'keyLabel' => ['nullable', 'string'],
        ];
    }

    /**
     * The request's own app, or an app of the manifest. While the manifest is not cached any plain app name passes,
     * and the send itself ends with a sentence when the app is not there.
     */
    private function isKnownApp(mixed $thread, mixed $app): bool
    {
        if (! $thread instanceof Thread || ! is_string($app)) {
            return true;
        }

        if (is_string($this->input('requestId')) && ThreadApiRequest::query()->where('thread_id', $thread->id)->where('public_id', $this->input('requestId'))->where('is_kept', true)->where('app', $app)->exists()) {
            return true;
        }

        $manifest = app(ThreadPreviewDevServer::class)->cachedManifest($thread);

        return $manifest === null ? preg_match('/\A[a-z0-9]+(-[a-z0-9]+)*\z/', $app) === 1 : $manifest->app($app) !== null;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['requestId.exists' => 'This request was deleted. Send it as a new request.'];
    }
}
