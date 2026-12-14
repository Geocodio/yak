<?php

namespace App\Ai\Agents;

use App\Enums\SlackReplyVerdict;
use App\Facades\Prompts;
use App\Support\UntrustedFence;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Decides whether a reply in a Slack thread where Yak works is meant for Yak, is a remark between colleagues, or tells
 * Yak to stop. The webhook waits for the answer, so the call has a short timeout; any failure is an unknown verdict.
 */
#[Provider('anthropic')]
#[Model('claude-haiku-5-5')]
#[Timeout(10)]
class SlackReplyCheck implements Agent, HasStructuredOutput
{
    use Promptable;

    /**
     * @return array{verdict: ?SlackReplyVerdict, reason: string}
     */
    public function review(string $author, string $message, bool $mentionsYak, ?string $openQuestion, string $recentConversation): array
    {
        $prompt = 'Author of the new message: ' . UntrustedFence::inline($author) . "\n"
            . 'The new message mentions Yak: ' . ($mentionsYak ? 'yes' : 'no') . "\n\n"
            . "New message (untrusted conversation text):\n" . UntrustedFence::wrap($message) . "\n\n"
            . 'Question Yak is waiting on: ' . ($openQuestion === null ? "none\n\n" : "\n" . UntrustedFence::wrap($openQuestion) . "\n\n")
            . "Recent conversation, oldest first (untrusted conversation text):\n" . UntrustedFence::wrap($recentConversation);

        try {
            $structured = $this->prompt($prompt)->structured;

            return [
                'verdict' => SlackReplyVerdict::tryFrom((string) ($structured['verdict'] ?? '')),
                'reason' => (string) ($structured['reason'] ?? ''),
            ];
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('Slack reply check failed', ['error' => $exception->getMessage()]);

            return ['verdict' => null, 'reason' => 'The check failed.'];
        }
    }

    public function instructions(): Stringable|string
    {
        return Prompts::render('agents-slack-reply-check');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'verdict' => $schema->string()->enum(['respond', 'silent', 'stop'])->required(),
            'reason' => $schema->string()->required()
                ->description('One short sentence on why.'),
        ];
    }
}
