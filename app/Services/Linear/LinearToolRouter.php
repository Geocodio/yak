<?php

namespace App\Services\Linear;

use App\Channels\Linear\LinearIssueClient;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Services\Threads\IdeaTicketTurn;
use App\Services\Threads\YakToolRouter;

/**
 * Serves the `link_linear_issue` tool: Claude links a ticket it created, or one the person named, to the thread family.
 * The tool runs in the thread driver, never in a web request.
 */
class LinearToolRouter implements YakToolRouter
{
    public const string BAD_INPUT_SENTENCE = 'Give issue as ENG-123 or a Linear link.';

    private const int CREATED_WITHIN_MINUTES = 30;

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

        $lookup = $this->client->lookup($reference);

        if ($lookup->outcome === 'failed') {
            return new YakToolResult(true, 'Linear could not be reached. Try again.');
        }

        $snapshot = $lookup->snapshot;

        if ($snapshot === null) {
            return new YakToolResult(true, 'No Linear ticket ' . trim($reference) . '.');
        }

        $isTrustedCreation = ($call->input['created'] ?? false) === true
            && $snapshot->createdAt !== null
            && $snapshot->createdAt->greaterThan(now()->subMinutes(self::CREATED_WITHIN_MINUTES));

        $row = $this->issues->link($thread, $snapshot, $isTrustedCreation ? 'created' : 'linked', null, extraAttributes: $isTrustedCreation ? [] : ['check_state' => 'asking']);

        $request = $call->input['request'] ?? null;
        IdeaTicketTurn::recordLinked($thread, $row, is_string($request) && $request !== '' ? $request : null);
        $this->sync->linked($row);

        return new YakToolResult(false, "Linked {$snapshot->identifier}." . ($row->check_state === 'asking' ? ' A person needs to confirm before Yak updates it.' : ''));
    }
}
