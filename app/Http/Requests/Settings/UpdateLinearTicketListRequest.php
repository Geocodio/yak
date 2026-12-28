<?php

namespace App\Http\Requests\Settings;

use App\Support\LinearTicketListOptions;
use Illuminate\Foundation\Http\FormRequest;

class UpdateLinearTicketListRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return LinearTicketListOptions::rules();
    }
}
