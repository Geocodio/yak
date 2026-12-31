<?php

namespace App\Http\Requests\Reviews;

class ChooseReviewCaseRequest extends ReviewPlaceRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['set' => ['required', 'integer'], 'key' => ['required', 'string', 'max:20'], 'side' => ['required', 'in:head,base']];
    }
}
