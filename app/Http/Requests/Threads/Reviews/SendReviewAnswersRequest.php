<?php

namespace App\Http\Requests\Threads\Reviews;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;

class SendReviewAnswersRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'steps' => ['sometimes', 'array', 'max:12'],
            'steps.*' => ['string', 'max:20'],
        ];
    }
}
