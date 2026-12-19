<?php

namespace App\Http\Requests\Threads;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use App\Models\Artifact;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadApiResponse;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreThreadNoteRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /** The longest range one note can pin. */
    private const int MAX_LINES = 200;

    /** One page path of the preview: a single leading slash (never `//` or `/\`), no control characters, at most 1024. */
    public const string SAFE_PATH = '/^\/(?![\/\\\\])[^\x00-\x1F\x7F]{0,1023}$/D';

    /**
     * A note with files comes as a form, its note as JSON in `payload`, so empty pinned lines stay empty strings. The
     * pinned lines arrive untrimmed; the body is trimmed here like every other typed text.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('payload'))) {
            $payload = json_decode((string) $this->input('payload'), true);
            $this->merge(is_array($payload) ? array_intersect_key($payload, array_flip(['body', 'surface', 'anchor'])) : []);
        }

        if (is_string($this->input('body'))) {
            $this->merge(['body' => trim((string) $this->input('body'))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $surfaces = config('yak.threads.app_notes') ? ['code', 'shared_file', 'app', 'api_response'] : ['code', 'shared_file', 'api_response'];

        return ['body' => ['required', 'string', 'max:2000'], 'surface' => ['required', Rule::in($surfaces)], 'anchor' => ['required', 'array']]
            + array_intersect_key(TaskAttachment::rules(), array_flip(['attachments', 'attachments.*']))
            + match ($this->input('surface')) {
                'shared_file' => $this->sharedFileRules(),
                'app' => config('yak.threads.app_notes') ? $this->appRules() : [],
                'api_response' => $this->apiResponseRules(),
                default => $this->codeRules(),
            };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return TaskAttachment::messages();
    }

    /**
     * An element of a rendered HTML file this thread shared, as the version the person was looking at.
     *
     * @return array<string, array<int, mixed>>
     */
    private function sharedFileRules(): array
    {
        $file = null;
        $lookedUp = false;
        $find = function () use (&$file, &$lookedUp): ?Artifact {
            if (! $lookedUp) {
                $lookedUp = true;
                $thread = $this->route('thread');
                $publicId = $this->input('anchor.artifactId');
                $file = ! $thread instanceof Thread || ! is_string($publicId) ? null : Artifact::query()
                    ->shared()
                    ->where('public_id', $publicId)
                    ->whereIn('yak_task_id', $thread->tasks()->select('id'))
                    ->with('versions')
                    ->first();
                $file = $file?->sharedKind() === 'report' ? $file : null;
            }

            return $file;
        };

        return [
            'anchor.artifactId' => ['required', 'string', fn (string $attribute, mixed $value, Closure $fail) => $find() === null ? $fail('This file is not one of the thread\'s shared HTML files.') : null],
            'anchor.version' => ['required', 'integer', 'min:1', fn (string $attribute, mixed $value, Closure $fail) => ($found = $find()) !== null && (int) $value > $found->currentVersion() ? $fail('That version does not exist.') : null],
            'anchor.yakId' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'anchor.selector' => ['required', 'string', 'max:1024'],
            'anchor.tag' => ['required', 'string', 'regex:/^[a-z][a-z0-9-]{0,31}$/'],
            'anchor.text' => ['present', 'string', 'max:200'],
            'anchor.elementPath' => ['nullable', 'string', 'max:1024'],
        ];
    }

    /**
     * A finished response of this thread's API requests or of one of its sub-threads, named by its public id.
     *
     * @return array<string, array<int, mixed>>
     */
    private function apiResponseRules(): array
    {
        return [
            'anchor.responseId' => ['required', 'string', 'max:20', function (string $attribute, mixed $value, Closure $fail): void {
                $thread = $this->route('thread');
                $response = $thread instanceof Thread && is_string($value) ? ThreadApiResponse::query()->notBaseBranch()->whereIn('thread_id', $thread->idsWithSubThreads())->whereHas('request', fn ($query) => $query->where('is_kept', true))->where('public_id', $value)->first(['state']) : null;

                if ($response === null || ! $response->state->isFinal()) {
                    $fail('This response is not a finished response of this thread.');
                }
            }],
        ];
    }

    /**
     * An element of the thread's running app: the page it is on (one path, never another host), where the element is
     * in the frame, and the frame's width, which the picture of the page is taken at.
     *
     * @return array<string, array<int, mixed>>
     */
    private function appRules(): array
    {
        $coordinate = ['required', 'numeric', 'min:0', 'max:100000'];

        return [
            'anchor.path' => ['required', 'string', 'regex:' . self::SAFE_PATH],
            'anchor.app' => ['nullable', 'string', 'max:20', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
            'anchor.selector' => ['required', 'string', 'max:1024'],
            'anchor.tag' => ['required', 'string', 'regex:/^[a-z][a-z0-9-]{0,31}$/'],
            'anchor.text' => ['present', 'string', 'max:200'],
            'anchor.elementPath' => ['nullable', 'string', 'max:1024'],
            'anchor.frameWidth' => ['required', 'integer', 'min:200', 'max:4000'],
            'anchor.rect' => ['required', 'array'],
            'anchor.rect.x' => $coordinate,
            'anchor.rect.y' => $coordinate,
            'anchor.rect.width' => $coordinate,
            'anchor.rect.height' => $coordinate,
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function codeRules(): array
    {
        $thread = $this->route('thread');
        $repo = $thread instanceof Thread ? $thread->repo : '';
        $startLine = (int) $this->input('anchor.startLine', 1);
        $endLine = (int) $this->input('anchor.endLine', $startLine);

        return [
            'anchor.repo' => ['required', 'string', Rule::in([$repo])],
            'anchor.path' => ['required', 'string', 'max:1024', 'not_regex:#^/#', 'not_regex:#(^|/)\.\.(/|$)#'],
            'anchor.side' => ['required', Rule::in(['old', 'new', 'file'])],
            'anchor.startLine' => ['required', 'integer', 'min:1'],
            'anchor.endLine' => ['required', 'integer', 'gte:anchor.startLine', 'max:' . ($startLine + self::MAX_LINES - 1)],
            'anchor.lines' => ['required', 'array', 'size:' . max(1, $endLine - $startLine + 1)],
            'anchor.lines.*' => ['present', 'string', 'max:2000'],
        ];
    }
}
