<?php

namespace App\Http\Requests\Threads;

use App\Models\Thread;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateThreadIdeaRequest extends FormRequest
{
    public function authorize(): bool
    {
        $thread = $this->route('thread');

        // A hidden thread, and one that is no idea, answer exactly like a missing one.
        abort_unless($thread instanceof Thread && Gate::allows('view', $thread) && $thread->is_idea, 404);

        return Gate::allows('drive', $thread);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'in:rest,open,let_go,bring_back'],
            'timezone' => ['required_with:until', 'nullable', 'timezone:all'],
            'until' => ['bail', 'nullable', 'date_format:Y-m-d', function (string $attribute, mixed $value, Closure $fail): void {
                $timezone = $this->input('timezone');
                $today = CarbonImmutable::now(is_string($timezone) && in_array($timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) ? $timezone : 'UTC');

                if ((string) $value <= $today->toDateString() || (string) $value > $today->addYears(5)->toDateString()) {
                    $fail('Pick a day after today, within five years.');
                }
            }],
        ];
    }
}
