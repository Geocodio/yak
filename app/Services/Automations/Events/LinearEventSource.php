<?php

namespace App\Services\Automations\Events;

use App\Channels\Linear\InputDriver;
use App\Enums\AutomationEventKind;
use App\Services\Automations\AutomationEvents;
use Illuminate\Http\Request;

/**
 * Turns Linear's `Issue` data webhook into events for automations. A Linear issue has no repository of its own. It gets
 * the one the way Yak maps a Linear task: a `repo: slug` line in the issue. Without one, only
 * automations that work in every repository, or in none in particular, wait for it. It needs the Issues resource
 * ticked in the Linear webhook, next to the agent session events.
 */
class LinearEventSource
{
    public function __construct(private readonly AutomationEvents $events) {}

    public function issue(Request $request): bool
    {
        $action = (string) $request->input('action');
        $kind = match (true) {
            $action === 'create' => AutomationEventKind::LinearIssueCreated,
            $action === 'update' && $request->has('updatedFrom.stateId') => AutomationEventKind::LinearIssueStateChanged,
            default => null,
        };

        if ($kind === null) {
            return false;
        }

        $id = (string) $request->input('data.id', '');

        $this->events->record($kind, $this->repositoryOf((string) $request->input('data.title', '') . "\n" . (string) $request->input('data.description', '')), [
            'identifier' => (string) $request->input('data.identifier', ''),
            'title' => (string) $request->input('data.title', ''),
            'url' => (string) $request->input('url', $request->input('data.url', '')),
            'state' => (string) $request->input('data.state.name', ''),
            'team' => (string) $request->input('data.team.key', ''),
            'labels' => array_values(array_filter(array_column((array) $request->input('data.labels', []), 'name'), is_string(...))),
            'author' => (string) $request->input('actor.name', ''),
        ], $kind->value . ':' . $id . ':' . ($kind === AutomationEventKind::LinearIssueStateChanged ? (string) $request->input('data.stateId', $request->input('createdAt', '')) : ''));

        return true;
    }

    /**
     * Reads the issue text alone, so the webhook never waits on the Linear API.
     */
    private function repositoryOf(string $text): ?string
    {
        return (new InputDriver)->detectRepo($text);
    }
}
