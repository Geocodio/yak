<?php

namespace App\Http\Requests\PrReviews;

use App\Models\PrReviewRating;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RateFindingRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'value' => ['required', Rule::in(['up', 'down'])],
            'reason' => ['nullable', Rule::in(array_keys(PrReviewRating::REASONS))],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
