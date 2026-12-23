<?php

namespace App\Http\Requests\Threads;

use App\Models\Thread;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use IntlTimeZone;

class UpdateThreadIdeaRequest extends FormRequest
{
    public function authorize(): bool
    {
        $thread = $this->route('thread');

        // A hidden thread, and one that is no idea, answer exactly like a missing one.
        abort_unless($thread instanceof Thread && Gate::allows('view', $thread) && $thread->is_idea, 404);

        return Gate::allows('drive', $thread);
    }

    /**
     * A browser can report an old name, such as `Asia/Calcutta`, that the time zone list of the server leaves out.
     */
    protected function prepareForValidation(): void
    {
        $timezone = $this->input('timezone');

        if (is_string($timezone)) {
            $this->merge(['timezone' => IntlTimeZone::getIanaID($timezone) ?: $timezone]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'in:rest,open,let_go,bring_back'],
            'timezone' => ['required_with:until', 'nullable', 'timezone:all_with_bc'],
            'until' => ['bail', 'nullable', 'date_format:Y-m-d', function (string $attribute, mixed $value, Closure $fail): void {
                $timezone = $this->input('timezone');
                $today = CarbonImmutable::now(is_string($timezone) && in_array($timezone, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true) ? $timezone : 'UTC');

                if ((string) $value <= $today->toDateString() || (string) $value > $today->addYears(5)->toDateString()) {
                    $fail('Pick a day after today, within five years.');
                }
            }],
        ];
    }
}
