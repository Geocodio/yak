<?php

namespace App\Services\Automations\Events;

use App\Channels\Sentry\InputDriver;
use App\Enums\AutomationEventKind;
use App\Models\Repository;
use App\Services\Automations\AutomationEvents;
use Illuminate\Http\Request;

/**
 * Turns what Sentry sends into events for automations. Payload only, no call to Sentry.
 *
 * An alert (`data.event`, action `triggered`) is `sentry.alert`; Yak's own alert also fires for regressions, and
 * Sentry does not say which, so those arrive as alerts. The issue webhook (`data.issue`) is new: it needs the
 * Issue subscription on the Sentry internal integration. Its `resolved` is `sentry.resolved` and its `unresolved`
 * with substatus `regressed` is `sentry.regressed`.
 */
class SentryEventSource
{
    public function __construct(private readonly AutomationEvents $events) {}

    public function alert(Request $request): void
    {
        $project = InputDriver::projectSlug($request);
        $issueId = (string) $request->input('data.event.issue_id', '');

        $this->events->record(AutomationEventKind::SentryAlert, $this->repositoryOf($project), [
            'issue_id' => $issueId,
            'title' => (string) $request->input('data.event.title', ''),
            'url' => (string) $request->input('data.event.web_url', ''),
            'level' => (string) $request->input('data.event.level', ''),
            'project' => $project,
        ], 'alert:' . $issueId . ':' . $request->input('data.event.event_id', ''));
    }

    /**
     * An issue webhook; true when the action was one of those that automations can wait for.
     */
    public function issue(Request $request): bool
    {
        $action = (string) $request->input('action');
        $substatus = (string) $request->input('data.issue.substatus', '');
        $kind = match (true) {
            $action === 'resolved' => AutomationEventKind::SentryResolved,
            $action === 'unresolved' && $substatus === 'regressed' => AutomationEventKind::SentryRegressed,
            default => null,
        };

        if ($kind === null) {
            return false;
        }

        $project = (string) $request->input('data.issue.project.slug', '');
        $issueId = (string) $request->input('data.issue.id', '');

        $this->events->record($kind, $this->repositoryOf($project), [
            'issue_id' => $issueId,
            'title' => (string) $request->input('data.issue.title', ''),
            'url' => (string) $request->input('data.issue.permalink', ''),
            'project' => $project,
            'author' => (string) $request->input('actor.name', ''),
        ], "{$action}:{$issueId}:" . $request->header('Request-ID', (string) $request->input('data.issue.lastSeen', '')));

        return true;
    }

    private function repositoryOf(string $project): ?string
    {
        return $project === '' ? null : Repository::forSentryProject($project)->where('is_active', true)->value('slug');
    }
}
