<?php

namespace App\Services\Threads\Api;

use App\Enums\ApiResponseState;
use App\Models\ThreadApiResponse;

/**
 * Tells whether two responses of one request are the same: the status and the body, with JSON compared by content.
 * It makes no statement for a body that was cut or is not text, for a response that did not answer, or when a code
 * fingerprint is unknown or equal. The rules agree with `compareResponses.ts`.
 */
class ApiResponseComparison
{
    /** Whether `$earlier` can stand for the code before a change that `$later` was sent after. */
    public function canCompare(ThreadApiResponse $later, ThreadApiResponse $earlier): bool
    {
        return $later->code_fingerprint !== null
            && $earlier->code_fingerprint !== null
            && $later->code_fingerprint !== $earlier->code_fingerprint
            && $this->hasComparableBody($later)
            && $this->hasComparableBody($earlier);
    }

    public function isSame(ThreadApiResponse $first, ThreadApiResponse $second): bool
    {
        return $first->status === $second->status && $this->content($first) === $this->content($second);
    }

    private function hasComparableBody(ThreadApiResponse $response): bool
    {
        return $response->state === ApiResponseState::Answered
            && ! $response->is_body_cut
            && ($response->response_body !== null || $response->body_bytes === 0);
    }

    private function content(ThreadApiResponse $response): string
    {
        $body = (string) $response->response_body;

        if (preg_match('/json/i', (string) $response->content_type) === 1) {
            $decoded = json_decode($body, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                return json_encode($this->sorted($decoded), JSON_THROW_ON_ERROR);
            }
        }

        return $body;
    }

    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map($this->sorted(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
