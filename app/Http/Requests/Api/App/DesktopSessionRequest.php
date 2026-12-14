<?php

namespace App\Http\Requests\Api\App;

use App\Support\DesktopPaths;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class DesktopSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'path' => [
                'required',
                'string',
                'max:' . DesktopPaths::MAX_LENGTH,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! DesktopPaths::isAllowed($value)) {
                        $fail('The path must be a page of this Yak.');
                    }
                },
            ],
        ];
    }

    public function desktopPath(): string
    {
        return (string) $this->validated('path');
    }
}
