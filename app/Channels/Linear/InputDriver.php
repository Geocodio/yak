<?php

namespace App\Channels\Linear;

use App\Channels\Contracts\InputDriver as InputDriverContract;
use App\DataTransferObjects\TaskDescription;
use App\Enums\TaskMode;
use App\Models\Repository;
use App\Services\RepoDetector;
use App\Services\TaskIntentClassification;
use App\Support\RepositoryMention;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class InputDriver implements InputDriverContract
{
    public function __construct(
        private readonly PromptContextRenderer $contextRenderer = new PromptContextRenderer,
        private readonly ?IssueFetcher $fetcher = null,
    ) {}

    private function fetcher(): IssueFetcher
    {
        return $this->fetcher ?? app(IssueFetcher::class);
    }

    /**
     * Parse a Linear AgentSessionEvent.created payload into a normalized
     * task description. Expects the session + issue blocks to be present
     * under `agentSession`.
     */
    public function parse(Request $request): TaskDescription
    {
        /** @var array{id?: string, issue?: array<string, mixed>, promptContext?: string, creator?: array{id?: string, name?: string, email?: string}} $session */
        $session = (array) $request->input('agentSession', []);
        /** @var array{id?: string, identifier?: string, title?: string, description?: string, url?: string} $issue */
        $issue = (array) ($session['issue'] ?? []);

        $identifier = (string) ($issue['identifier'] ?? '');
        $title = (string) ($issue['title'] ?? '');
        $description = (string) ($issue['description'] ?? '');
        $issueUrl = (string) ($issue['url'] ?? '');
        $issueId = (string) ($issue['id'] ?? '');
        $sessionId = (string) ($session['id'] ?? '');
        $promptContextXml = (string) ($session['promptContext'] ?? '');

        $externalId = $identifier !== '' ? "LINEAR-{$identifier}" : $issueId;
        $mode = $this->detectMode($title, $issue, $issueId);
        $repository = RepositoryMention::repoLine($description);
        $parsed = app(IssueImages::class)->extract($this->composeBody($title, $description, $promptContextXml));

        $payloadCreator = $session['creator']['name'] ?? null;
        $payloadCreatorId = $session['creator']['id'] ?? null;
        $payloadCreatorEmail = $session['creator']['email'] ?? null;
        $people = $this->fetcher()->sessionPeople($sessionId);
        $actorName = $request->input('actor.name');
        $creatorName = $people['creator']
            ?? (is_string($payloadCreator) && trim($payloadCreator) !== '' ? $payloadCreator : null)
            ?? (is_string($actorName) && trim($actorName) !== '' ? $actorName : null);

        return new TaskDescription(
            title: Str::limit($title, 100),
            body: $parsed['text'],
            channel: 'linear',
            externalId: $externalId,
            repository: $repository?->name,
            opensWithRepository: $repository?->isLeading === true,
            metadata: [
                'mode' => $mode->value,
                'title' => $title,
                'description' => $description,
                'images' => $parsed['images'],
                'linear_issue_id' => $issueId,
                'linear_issue_identifier' => $identifier,
                'linear_issue_url' => $issueUrl,
                'linear_agent_session_id' => $sessionId,
                'creator_name' => $creatorName,
                'assignee_name' => $people['assignee'] ?? null,
                'creator_id' => $people['creator_id'] ?? (is_string($payloadCreatorId) && $payloadCreatorId !== '' ? $payloadCreatorId : null),
                'creator_email' => $people['creator_email'] ?? (is_string($payloadCreatorEmail) && $payloadCreatorEmail !== '' ? $payloadCreatorEmail : null),
                'assignee_email' => $people['assignee_email'] ?? null,
            ],
        );
    }

    /**
     * Research mode is triggered by either (a) the word "research"
     * anywhere in the issue title or (b) a label named "research" on
     * the issue. The label path catches semantically-obvious research
     * tasks where the title happens to read like a fix ("Replace X
     * with Y — evaluate options"), while the title path keeps the
     * low-friction "Research: …" prefix working.
     *
     * Linear's `AgentSessionEvent.created` webhook omits labels from
     * the issue payload, so the in-payload check rarely fires — the
     * authoritative check is a GraphQL lookup via IssueFetcher,
     * which runs with a short timeout and falls back to fix mode on
     * any failure (so a Linear outage can't block task creation).
     *
     * @param  array<string, mixed>  $issue  Raw issue payload from the
     *                                       Linear webhook.
     * @param  string  $issueId  The Linear issue UUID, used for the
     *                           GraphQL fallback lookup.
     */
    private function detectMode(string $title, array $issue, string $issueId): TaskMode
    {
        if (preg_match('/\bresearch\b/i', $title)) {
            return TaskMode::Research;
        }

        if ($this->hasLabel($issue, 'research')) {
            return TaskMode::Research;
        }

        if ($issueId !== '' && $this->fetcher()->hasLabel($issueId, 'research')) {
            return TaskMode::Research;
        }

        $description = (string) ($issue['description'] ?? '');
        $classifierInput = trim($title . "\n\n" . $description);

        return app(TaskIntentClassification::class)->classify($classifierInput);
    }

    /**
     * @param  array<string, mixed>  $issue
     */
    private function hasLabel(array $issue, string $labelName): bool
    {
        $labels = $issue['labels'] ?? null;

        // Normalise to a flat list of label entries. Linear sometimes
        // sends a plain array, sometimes a { nodes: […] } connection
        // wrapper.
        if (is_array($labels) && isset($labels['nodes']) && is_array($labels['nodes'])) {
            $labels = $labels['nodes'];
        }

        if (! is_array($labels)) {
            return false;
        }

        foreach ($labels as $label) {
            $name = is_array($label) ? ($label['name'] ?? '') : $label;
            if (is_string($name) && strcasecmp($name, $labelName) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The slug of the repository that an issue names with `repo: owner/name` or a link, for an event without a person.
     * Without a slug the event wakes every automation on all repositories, so one that is switched off keeps its slug, and
     * a name that several repositories share stays as it is, which is no repository.
     */
    public function detectRepo(string $description): ?string
    {
        $name = RepositoryMention::repoLine($description)?->name;

        if ($name === null) {
            return null;
        }

        $matching = RepoDetector::matching($name, null);

        return match (count($matching)) {
            0 => Repository::resolveFromGitHub(null, $name)->slug ?? Repository::query()->where('slug', 'like', '%/' . addcslashes($name, '%_\\'))->value('slug'),
            1 => $matching[0]->slug,
            default => $name,
        };
    }

    /**
     * Compose the task body from title + description, appending the
     * markdown-rendered promptContext when Linear supplied one. Falls
     * back gracefully when promptContext is empty or unparseable.
     */
    private function composeBody(string $title, string $description, string $promptContextXml): string
    {
        $core = $description !== '' ? "{$title}\n\n{$description}" : $title;

        $contextMarkdown = $this->contextRenderer->render($promptContextXml);
        if ($contextMarkdown === '') {
            return $core;
        }

        return "{$core}\n\n---\n\n{$contextMarkdown}";
    }
}
