<?php

namespace App\Http\Requests\Threads\Reviews;

use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use Illuminate\Foundation\Http\FormRequest;

class PostReviewReplyRequest extends FormRequest
{
    use AuthorizesThreadDriving;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'body' => ['sometimes', 'string', 'max:4000'],
            'as_comment' => ['sometimes', 'boolean'],
        ];
    }
}
