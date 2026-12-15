<?php

namespace App\Channels\Sentry;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Service
{
    /** Name of the alerts Yak creates, so a person can tell them from their own. */
    public const string WORKFLOW_NAME = 'Yak: fix new issues';

    private const int TIMEOUT_SECONDS = 20;

    /**
     * @return array<int, array{id: string, slug: string, name: string}>
     */
    public function listProjects(): array
    {
        $authToken = (string) config('yak.channels.sentry.auth_token');
        $orgSlug = (string) config('yak.channels.sentry.org_slug');

        if (! $authToken || ! $orgSlug) {
            return [];
        }

        $response = $this->client()->get($this->orgUrl('projects/'));

        if (! $response->successful()) {
            Log::warning('Sentry listProjects failed', [
                'status' => $response->status(),
                'body' => Str::limit($response->body(), 200),
                'hint' => $response->status() === 403
                    ? 'Sentry auth token likely missing org:read / project:read scope'
                    : null,
            ]);

            return [];
        }

        /** @var array<int, mixed> $json */
        $json = $response->json();

        /** @var array<int, array{id: string, slug: string, name: string}> $projects */
        $projects = collect($json)
            ->map(fn (array $project): array => [
                'id' => (string) ($project['id'] ?? ''),
                'slug' => $project['slug'],
                'name' => $project['name'],
            ])
            ->sortBy('name')
            ->values()
            ->all();

        return $projects;
    }

    /**
     * Whether Yak can manage alerts: a token, an organization and the integration the alerts call.
     */
    public function canSyncAlerts(): bool
    {
        return (string) config('yak.channels.sentry.auth_token') !== ''
            && (string) config('yak.channels.sentry.org_slug') !== ''
            && $this->appSlug() !== '';
    }

    public function appSlug(): string
    {
        return (string) config('yak.channels.sentry.app_slug');
    }

    /**
     * The id of the detector that watches every issue of the project.
     *
     * @throws SentryApiException|ConnectionException
     */
    public function issueStreamDetectorId(string $projectSlug): int
    {
        $detectors = $this->check($this->client()->get($this->orgUrl('detectors/'), ['project' => $projectSlug]))->json();

        foreach (is_array($detectors) ? $detectors : [] as $detector) {
            if (($detector['type'] ?? null) === 'issue_stream') {
                return (int) $detector['id'];
            }
        }

        throw new SentryApiException("Sentry has no issue stream detector for project \"{$projectSlug}\".");
    }

    /**
     * The alert body that sends the project's issues to Yak's integration when they pass the policy.
     *
     * @return array<string, mixed>
     */
    public function workflowBody(int $detectorId, SentryPolicy $policy): array
    {
        $trigger = fn (string $type): array => ['type' => $type, 'comparison' => true, 'conditionResult' => true];

        return [
            'name' => self::WORKFLOW_NAME,
            'enabled' => true,
            'detectorIds' => [$detectorId],
            'config' => ['frequency' => 1440],
            'environment' => null,
            'triggers' => [
                'logicType' => 'any-short',
                'conditions' => [$trigger('first_seen_event'), $trigger('reappeared_event'), $trigger('regression_event')],
            ],
            'actionFilters' => [[
                'logicType' => 'all',
                'conditions' => [
                    ['type' => 'level', 'comparison' => ['level' => $policy->levelNumber(), 'match' => 'gte'], 'conditionResult' => true],
                    ['type' => 'event_frequency_count', 'comparison' => ['value' => $policy->values['eventCount'], 'interval' => $policy->values['window']], 'conditionResult' => true],
                ],
                'actions' => [[
                    'type' => 'webhook',
                    'integrationId' => null,
                    'data' => [],
                    'config' => ['targetType' => null, 'targetDisplay' => null, 'targetIdentifier' => $this->appSlug()],
                    'status' => 'active',
                ]],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return string the id of the new alert
     *
     * @throws SentryApiException|ConnectionException
     */
    public function createWorkflow(array $body): string
    {
        return (string) $this->check($this->client()->post($this->orgUrl('workflows/'), $body))->json('id');
    }

    /**
     * @param  array<string, mixed>  $body  the whole alert, not a part
     *
     * @throws SentryApiException|ConnectionException
     */
    public function updateWorkflow(string $id, array $body): void
    {
        $this->check($this->client()->put($this->orgUrl("workflows/{$id}/"), $body));
    }

    /**
     * An alert that is already gone counts as deleted.
     *
     * @throws SentryApiException|ConnectionException
     */
    public function deleteWorkflow(string $id): void
    {
        $response = $this->client()->delete($this->orgUrl("workflows/{$id}/"));

        if ($response->status() !== 404) {
            $this->check($response);
        }
    }

    /**
     * Every alert of the organization, with the integration slugs that its actions call.
     *
     * @return list<array{id: string, name: string, targets: list<string>}>
     *
     * @throws SentryApiException|ConnectionException
     */
    public function listWorkflows(): array
    {
        $workflows = [];
        $cursor = null;

        for ($page = 0; $page < 20; $page++) {
            $response = $this->check($this->client()->get($this->orgUrl('workflows/'), array_filter(['cursor' => $cursor])));

            foreach ((array) $response->json() as $workflow) {
                $workflows[] = [
                    'id' => (string) $workflow['id'],
                    'name' => (string) ($workflow['name'] ?? ''),
                    'targets' => $this->webhookTargets($workflow),
                ];
            }

            $cursor = $this->nextCursor($response);

            if ($cursor === null) {
                break;
            }
        }

        return $workflows;
    }

    /**
     * One page of the project's unresolved issues that pass the policy, most frequent first.
     *
     * @return array{issues: list<array<string, mixed>>, next: string|null}
     *
     * @throws SentryApiException|ConnectionException
     */
    public function listIssues(string $projectId, SentryPolicy $policy, ?string $cursor = null): array
    {
        $query = sprintf(
            'is:unresolved level:[%s] timesSeen:>=%d lastSeen:-%s',
            implode(',', $policy->levels()),
            $policy->values['eventCount'],
            $policy->values['window'],
        );

        $response = $this->check($this->client()->get($this->orgUrl('issues/'), array_filter([
            'project' => $projectId,
            'query' => $query,
            'sort' => 'freq',
            'limit' => 100,
            'cursor' => $cursor,
        ])));

        /** @var list<array<string, mixed>> $issues */
        $issues = array_values((array) $response->json());

        return ['issues' => $issues, 'next' => $this->nextCursor($response)];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws SentryApiException|ConnectionException
     */
    public function latestEvent(string $issueId): array
    {
        /** @var array<string, mixed> */
        return (array) $this->check($this->client()->get($this->orgUrl("issues/{$issueId}/events/latest/")))->json();
    }

    /**
     * @param  array<string, mixed>  $workflow
     * @return list<string>
     */
    private function webhookTargets(array $workflow): array
    {
        $targets = [];

        foreach ((array) ($workflow['actionFilters'] ?? []) as $filter) {
            foreach ((array) ($filter['actions'] ?? []) as $action) {
                if (($action['type'] ?? null) === 'webhook' && is_string($action['config']['targetIdentifier'] ?? null)) {
                    $targets[] = $action['config']['targetIdentifier'];
                }
            }
        }

        return $targets;
    }

    /**
     * Sentry marks a following page as `rel="next"; results="true"; cursor="..."` in the Link header.
     */
    private function nextCursor(Response $response): ?string
    {
        foreach (explode(',', $response->header('Link')) as $link) {
            if (str_contains($link, 'rel="next"') && str_contains($link, 'results="true"') && preg_match('/cursor="([^"]+)"/', $link, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * @throws SentryApiException|ConnectionException
     */
    private function check(Response $response): Response
    {
        if (! $response->successful()) {
            Log::warning('Sentry call failed', ['url' => Str::before((string) $response->effectiveUri(), '?'), 'status' => $response->status(), 'body' => Str::limit($response->body(), 200)]);

            throw SentryApiException::from($response);
        }

        return $response;
    }

    private function client(): PendingRequest
    {
        return Http::withToken((string) config('yak.channels.sentry.auth_token'))->timeout(self::TIMEOUT_SECONDS);
    }

    private function orgUrl(string $path): string
    {
        return rtrim((string) config('yak.channels.sentry.region_url'), '/') . '/api/0/organizations/' . config('yak.channels.sentry.org_slug') . '/' . $path;
    }
}
