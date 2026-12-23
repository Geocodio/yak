<?php

namespace App\Http\Requests\Settings;

use App\Support\ListArrangement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateListArrangementRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $list = (string) $this->route('list');

        return [
            'group' => ['present', 'nullable', Rule::in(ListArrangement::GROUPINGS[$list])],
            'subgroup' => ['present', 'nullable', Rule::in(ListArrangement::GROUPINGS[$list])],
            'hidden' => ['present', 'array'],
            'hidden.*' => [Rule::in(ListArrangement::COLUMNS[$list])],
        ];
    }
}
