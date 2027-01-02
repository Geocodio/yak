<?php

namespace App\Http\Requests\Api\App;

use App\Http\Requests\Threads\Stack\UpdateStackLimitRequest;
use App\Models\Thread;
use App\Services\Stacks\ChildAwakeLimit;

class UpdateAppStackLimitRequest extends UpdateStackLimitRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['limit' => ['required', 'integer', 'between:0,' . $this->maximum()]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['limit.between' => 'Choose between 0 (as many as fit) and ' . $this->maximum() . '.'];
    }

    /** The number that the app got as `limit.max`. */
    private function maximum(): int
    {
        /** @var Thread $thread */
        $thread = $this->route('thread');

        return app(ChildAwakeLimit::class)->maximum($thread->rootThread());
    }
}
