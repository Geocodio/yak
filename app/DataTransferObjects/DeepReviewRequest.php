<?php

namespace App\DataTransferObjects;

use App\Support\ModelText;

/**
 * Whether the fast pass asked for a deep review in its `## Deep review` section.
 */
final readonly class DeepReviewRequest
{
    public function __construct(
        public bool $requested,
        public string $reason,
    ) {}

    public static function fromAgentOutput(string $agentOutput): self
    {
        if (! preg_match('/^#{1,6}[ \t]*deep review[ \t]*$\R+[ \t]*(?:\*\*)?(yes|no)\b(?:\*\*)?[ \t]*(?:\R+[ \t]*((?!#)\S[^\r\n]*)?)?/im', $agentOutput, $matches)) {
            return new self(false, '');
        }

        return new self(strtolower($matches[1]) === 'yes', mb_substr(ModelText::plain($matches[2] ?? ''), 0, 200));
    }
}
