<?php

namespace App\Http\Requests\Reviews;

class RequestReviewCaseRequest extends ReviewPlaceRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['request' => ['required', 'string', 'min:3', 'max:1000']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['request.required' => 'Say what the case must show.', 'request.min' => 'Say what the case must show.'];
    }
}
