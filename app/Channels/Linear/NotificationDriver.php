<?php

namespace App\Channels\Linear;

use App\Channels\Contracts\NotificationDriver as NotificationDriverContract;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Models\YakTask;
use App\Services\Linear\LinearIssueSync;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\Http;

class NotificationDriver implements NotificationDriverContract
{
    use ResolvesLinearAccessToken;

    private const GRAPHQL_ENDPOINT = 'https://api.linear.app/graphql';

    /**
     * Every ticket linked to the task's thread family hears about the notification.
     */
    public function send(YakTask $task, NotificationType $type, string $message): void
    {
        app(LinearIssueSync::class)->notify($task, $type, $message);
    }

    /**
     * Post the notification to one agent session as an activity, followed by the session plan for the task's stage.
     */
    public function sendToSession(string $sessionId, YakTask $task, NotificationType $type, string $message): void
    {
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $sessionId === '') {
            return;
        }

        $this->sendAgentActivity($accessToken, $sessionId, $this->activityTypeForTask($task, $type), $message);

        $stage = SessionPlanStage::forTask($task, $type);
        if ($stage !== null) {
            $this->sendSessionPlan($accessToken, $sessionId, $task, $stage);
        }
    }

    /**
     * Post a freeform agent activity without going through the
     * notification-type mapping. Used by the webhook controller's
     * `prompted` path and any ad-hoc session interactions.
     */
    public function postAgentActivity(string $sessionId, string $type, string $body): void
    {
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $sessionId === '') {
            return;
        }

        $this->sendAgentActivity($accessToken, $sessionId, $type, $body);
    }

    /**
     * Post an `action` activity to the Linear agent session timeline,
     * recording a concrete action taken and its optional outcome.
     * Used for milestones like "PR opened" where a result URL is available.
     */
    public function postAction(string $sessionId, string $action, ?string $result = null): void
    {
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $sessionId === '') {
            return;
        }

        $this->sendAgentActivityContent($accessToken, $sessionId, [
            'type' => 'action',
            'action' => $action,
            'result' => $result,
        ]);
    }

    /**
     * Point the agent session at the task's dashboard page. Linear shows
     * external URLs as links on the session, and setting one also counts
     * as a response to a freshly created session.
     */
    public function setSessionDashboardUrl(YakTask $task): void
    {
        $sessionId = (string) $task->linear_agent_session_id;
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $sessionId === '') {
            return;
        }

        $dashboardLink = $this->taskDashboardLink($task);

        if ($dashboardLink === null) {
            return;
        }

        $this->sendSessionUpdate($accessToken, $sessionId, [
            'externalUrls' => [
                ['label' => 'Yak dashboard', 'url' => $dashboardLink],
            ],
        ]);
    }

    /**
     * Add a link to the agent session without replacing the links it
     * already has.
     */
    public function addSessionExternalUrl(string $sessionId, string $label, string $url): void
    {
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $sessionId === '' || $url === '') {
            return;
        }

        $this->sendSessionUpdate($accessToken, $sessionId, [
            'addedExternalUrls' => [
                ['label' => $label, 'url' => $url],
            ],
        ]);
    }

    /**
     * Replace the agent session plan with the checklist for the given
     * stage, derived from the task's status when no stage is given.
     */
    public function syncSessionPlan(YakTask $task, ?SessionPlanStage $stage = null, ?string $sessionId = null): void
    {
        $stage ??= SessionPlanStage::forTask($task);
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $stage === null) {
            return;
        }

        $this->sendSessionPlan($accessToken, $sessionId ?? (string) $task->linear_agent_session_id, $task, $stage);
    }

    /**
     * Map Yak's NotificationType to one of Linear's agent activity
     * content types. Linear derives the session state from the last
     * activity: `thought` and `action` keep it active, `elicitation`
     * awaits input, `response` completes it and `error` fails it.
     */
    public function activityTypeFor(NotificationType $type): string
    {
        return match ($type) {
            NotificationType::Result, NotificationType::Cancelled => 'response',
            NotificationType::Error, NotificationType::Expiry => 'error',
            NotificationType::Clarification, NotificationType::HeldStep, NotificationType::Reminder => 'elicitation',
            default => 'thought',
        };
    }

    /**
     * Move the Linear issue associated with a task to a specific
     * workflow state. Returns silently when no connection or issue UUID
     * is available.
     */
    public function setIssueState(YakTask $task, string $stateId): void
    {
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $stateId === '') {
            return;
        }

        $issueId = $this->resolveLinearIssueId($task);
        if ($issueId === '') {
            return;
        }

        $this->postIssueState($accessToken, $issueId, $stateId);
    }

    /**
     * Attach a URL to the Linear issue so it persists as a first-
     * class attachment on the issue (visible under the Attachments
     * section, findable long after the agent session ends). Used for
     * research report links.
     */
    public function createIssueAttachment(YakTask $task, string $title, string $url, ?string $subtitle = null): void
    {
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $url === '' || $title === '') {
            return;
        }

        $issueId = $this->resolveLinearIssueId($task);
        if ($issueId === '') {
            return;
        }

        $input = [
            'issueId' => $issueId,
            'title' => $title,
            'url' => $url,
        ];
        if ($subtitle !== null && $subtitle !== '') {
            $input['subtitle'] = $subtitle;
        }

        Http::withToken($accessToken)
            ->post(self::GRAPHQL_ENDPOINT, [
                'query' => 'mutation($input: AttachmentCreateInput!) { attachmentCreate(input: $input) { success } }',
                'variables' => ['input' => $input],
            ]);
    }

    /**
     * A task that already succeeded keeps its session complete: later
     * notices, such as a failed walkthrough render, go out as `response`
     * so they do not flip a finished session to active or error.
     */
    private function activityTypeForTask(YakTask $task, NotificationType $type): string
    {
        if ($task->status === TaskStatus::Success) {
            return 'response';
        }

        return $this->activityTypeFor($type);
    }

    private function sendSessionPlan(string $accessToken, string $sessionId, YakTask $task, SessionPlanStage $stage): void
    {
        $plan = SessionPlan::build($task, $stage);
        if ($sessionId === '' || $plan === null) {
            return;
        }

        $this->sendSessionUpdate($accessToken, $sessionId, ['plan' => $plan]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function sendSessionUpdate(string $accessToken, string $sessionId, array $input): void
    {
        Http::withToken($accessToken)
            ->post(self::GRAPHQL_ENDPOINT, [
                'query' => 'mutation($id: String!, $input: AgentSessionUpdateInput!) { agentSessionUpdate(id: $id, input: $input) { success } }',
                'variables' => [
                    'id' => $sessionId,
                    'input' => $input,
                ],
            ]);
    }

    private function sendAgentActivity(string $accessToken, string $sessionId, string $type, string $body): void
    {
        $this->sendAgentActivityContent($accessToken, $sessionId, [
            'type' => $type,
            'body' => $body,
        ]);
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function sendAgentActivityContent(string $accessToken, string $sessionId, array $content): void
    {
        Http::withToken($accessToken)
            ->post(self::GRAPHQL_ENDPOINT, [
                'query' => 'mutation($input: AgentActivityCreateInput!) { agentActivityCreate(input: $input) { success } }',
                'variables' => [
                    'input' => [
                        'agentSessionId' => $sessionId,
                        'content' => $content,
                    ],
                ],
            ]);
    }

    private function postIssueState(string $accessToken, string $issueId, string $stateId): void
    {
        Http::withToken($accessToken)
            ->post(self::GRAPHQL_ENDPOINT, [
                'query' => 'mutation($issueId: String!, $stateId: String!) { issueUpdate(id: $issueId, input: { stateId: $stateId }) { success } }',
                'variables' => [
                    'issueId' => $issueId,
                    'stateId' => $stateId,
                ],
            ]);
    }

    /**
     * Resolve the Linear issue UUID for GraphQL calls. Tasks stash the
     * UUID in context metadata; fall back to external_id if for some
     * reason context is empty.
     */
    public function resolveLinearIssueId(YakTask $task): string
    {
        $context = json_decode((string) $task->context, true);
        if (is_array($context) && ! empty($context['linear_issue_id'])) {
            return (string) $context['linear_issue_id'];
        }

        return (string) $task->external_id;
    }

    private function taskDashboardLink(YakTask $task): ?string
    {
        return TaskPageUrl::for($task);
    }

    protected function refreshFailureLogMessage(): string
    {
        return 'LinearNotificationDriver skipped: refresh failed';
    }
}
