<?php

namespace App\Http\Requests\Api\App;

use App\Http\Requests\Threads\StoreThreadRequest;

class StoreAppThreadRequest extends StoreThreadRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'mode' => ['required', 'in:fix,research'],
            // The app starts no thread from a Linear ticket, so there is always a description.
            'description' => ['required', 'string', 'min:3', 'max:10000'],
            'send_key' => ['required', 'uuid'],
        ];
    }
}
