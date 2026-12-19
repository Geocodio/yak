<?php

namespace App\Http\Requests\Api\App;

use App\Http\Requests\Threads\SendThreadMessageRequest;

class SendAppThreadMessageRequest extends SendThreadMessageRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'attachment_refs' => ['nullable', 'array', 'max:' . (int) config('yak.attachments.max_files')],
            'send_key' => ['required', 'uuid'],
        ];
    }
}
