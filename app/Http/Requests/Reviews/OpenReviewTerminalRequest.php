<?php

namespace App\Http\Requests\Reviews;

class OpenReviewTerminalRequest extends ReviewPlaceRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['side' => ['required', 'in:head,base']];
    }
}
