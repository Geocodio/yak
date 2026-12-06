<?php

namespace App\Http\Requests\Threads;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use App\Models\Thread;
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
        $thread = $this->route('thread');
        $repo = $thread instanceof Thread ? $thread->repo : '';
        $startLine = (int) $this->input('anchor.startLine', 1);
        $endLine = (int) $this->input('anchor.endLine', $startLine);

        return [
            'body' => ['required', 'string', 'max:2000'],
            'surface' => ['required', Rule::in(['code'])],
            'anchor' => ['required', 'array'],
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
