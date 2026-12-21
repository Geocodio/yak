<?php

namespace App\Http\Requests\Threads;

use App\Enums\EffortLevel;
use App\Enums\MessageDelivery;
use App\Http\Requests\Concerns\AcknowledgesPrivatePublish;
use App\Http\Requests\Concerns\AuthorizesThreadDriving;
use App\Models\TaskAttachment;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SendThreadMessageRequest extends FormRequest
{
    use AcknowledgesPrivatePublish;
    use AuthorizesThreadDriving;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:20000'],
            'model' => ['nullable', 'string', ClaudeModelCatalog::rule()],
            'effort' => ['nullable', Rule::enum(EffortLevel::class)],
            'intent' => ['nullable', 'string', 'in:add_preview_manifest,fix_preview,record_walkthrough,record_walkthrough_and_open_pr'],
            ThreadPublishGuard::ACKNOWLEDGEMENT_KEY => ['sometimes', 'boolean'],
            'send_key' => ['nullable', 'uuid'],
            'delivery' => ['nullable', Rule::enum(MessageDelivery::class)],
            'hold_ids' => ['nullable', 'array', 'max:100'],
            'hold_ids.*' => ['string', 'max:40'],
            ...TaskAttachment::rules(),
        ];
    }

    /**
     * The ids of the open held steps the page showed when the person sent the message: a reply answers only those.
     *
     * @return list<string>
     */
    public function shownHoldIds(): array
    {
        return array_values(array_map(strval(...), (array) ($this->validated('hold_ids') ?? [])));
    }

    /**
     * Steer reaches the running turn; AfterTurn waits for it to finish and starts its own.
     */
    public function delivery(): MessageDelivery
    {
        return MessageDelivery::tryFrom((string) $this->validated('delivery')) ?? MessageDelivery::Steer;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return TaskAttachment::messages();
    }
}
