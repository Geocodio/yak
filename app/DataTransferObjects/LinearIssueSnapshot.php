<?php

namespace App\DataTransferObjects;

use Carbon\CarbonImmutable;

/**
 * A Linear issue as the thread header shows it: identity, title, state and assignee.
 */
final readonly class LinearIssueSnapshot
{
    public function __construct(
        public string $id,
        public string $identifier,
        public string $title,
        public string $url,
        public ?string $teamId = null,
        public ?string $stateName = null,
        public ?string $stateType = null,
        public ?string $assigneeName = null,
        public ?string $assigneeEmail = null,
        public ?CarbonImmutable $createdAt = null,
        public ?string $teamKey = null,
        public bool $isTeamPrivate = true,
    ) {}

    /**
     * @param  array<string, mixed>  $node  A Linear `Issue` node: id, identifier, title, url, createdAt, team{id,key,visibility}, state{name,type}, assignee{name,email}.
     */
    public static function fromGraphql(array $node): self
    {
        return new self(
            id: (string) $node['id'],
            identifier: (string) $node['identifier'],
            title: (string) $node['title'],
            url: (string) $node['url'],
            teamId: $node['team']['id'] ?? null,
            stateName: $node['state']['name'] ?? null,
            stateType: $node['state']['type'] ?? null,
            assigneeName: $node['assignee']['name'] ?? null,
            assigneeEmail: $node['assignee']['email'] ?? null,
            createdAt: isset($node['createdAt']) ? CarbonImmutable::parse($node['createdAt']) : null,
            teamKey: $node['team']['key'] ?? null,
            // A team that Linear says nothing about counts as private.
            isTeamPrivate: ($node['team']['visibility'] ?? null) !== 'public',
        );
    }
}
