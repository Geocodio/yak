<?php

namespace App\Services\Linear;

use App\Channels\Linear\LinearIssueClient;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Services\Threads\YakToolRouter;

/**
 * Serves the `link_linear_issue` tool: Claude links a ticket it created, or one the person named, to the thread family.
 * The tool runs in the thread driver, never in a web request.
 */
class LinearToolRouter implements YakToolRouter
{
    public const string BAD_INPUT_SENTENCE = 'Give issue as ENG-123 or a Linear link.';

    public function __construct(
        private readonly YakToolRouter $inner,
        private readonly LinearIssueClient $client,
        private readonly ThreadLinearIssues $issues,
        private readonly LinearIssueSync $sync,
    ) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        return match ($call->tool) {
            'link_linear_issue' => $this->link($thread, $call),
            default => $this->inner->handle($thread, $call),
        };
    }

    private function link(Thread $thread, YakToolCall $call): YakToolResult
    {
        $reference = $call->input['issue'] ?? null;

        if (! is_string($reference) || ! $this->client->isReference($reference)) {
            return new YakToolResult(true, self::BAD_INPUT_SENTENCE);
        }

        if (LinearOauthConnection::active() === null) {
            return new YakToolResult(true, 'Linear is not connected.');
        }

        $snapshot = $this->client->find($reference);

        if ($snapshot === null) {
            return new YakToolResult(true, 'No Linear ticket ' . trim($reference) . '.');
        }

        $origin = ($call->input['created'] ?? false) === true ? 'created' : 'linked';
        $this->sync->linked($this->issues->link($thread, $snapshot, $origin, null));

        return new YakToolResult(false, "Linked {$snapshot->identifier}.");
    }
}
