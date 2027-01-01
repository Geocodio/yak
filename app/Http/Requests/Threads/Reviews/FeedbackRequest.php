<?php

namespace App\Http\Requests\Threads\Reviews;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A press on what people said on one pull request. Each button sends the fields of its own.
 */
class FeedbackRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'repo' => ['required', 'string', 'max:191'],
            'number' => ['required', 'integer', 'min:1'],
            ...match ($this->route()?->getName()) {
                'threads.feedback.reply' => [
                    'key' => ['required', 'string', 'max:64', 'regex:/^(thread|review|comment):[0-9]+$/'],
                    'body' => ['required', 'string', 'max:10000'],
                ],
                'threads.feedback.choose' => [
                    'clash' => ['required', 'string', 'max:64'],
                    'login' => ['present', 'nullable', 'string', 'max:100'],
                    'reason' => ['nullable', 'string', 'max:2000'],
                ],
                'threads.feedback.ask-again' => [
                    'login' => ['required', 'string', 'max:100'],
                ],
                default => [],
            },
        ];
    }
}
