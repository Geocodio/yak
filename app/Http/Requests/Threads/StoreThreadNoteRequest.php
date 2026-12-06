<?php

namespace App\Http\Requests\Threads;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use App\Models\Artifact;
use App\Models\Thread;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreThreadNoteRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /** The longest range one note can pin. */
    private const int MAX_LINES = 200;

    /**
     * The pinned lines arrive untrimmed; the body is trimmed here like every other typed text.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => trim((string) $this->input('body'))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $isSharedFile = $this->input('surface') === 'shared_file';

        return ['body' => ['required', 'string', 'max:2000'], 'surface' => ['required', Rule::in(['code', 'shared_file'])], 'anchor' => ['required', 'array']]
            + ($isSharedFile ? $this->sharedFileRules() : $this->codeRules());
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
