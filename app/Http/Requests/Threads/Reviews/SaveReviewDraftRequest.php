<?php

namespace App\Http\Requests\Threads\Reviews;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;

class SaveReviewDraftRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'step' => ['required', 'string', 'max:20'],
            'choices' => ['present', 'array', 'max:4'],
            'choices.*' => ['string', 'max:80'],
            'other' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
