<?php

namespace App\Channels\Slack;

use App\Channels\RepositoryEntryReply;
use App\Enums\TaskStatus;
use App\Http\Concerns\VerifiesWebhookSignature;
use App\Http\Controllers\Controller;
use App\Jobs\ApplyCoOwnerDecisionJob;
use App\Jobs\ApplyEarlyWarningChoiceJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\PendingSteeringMessage;
use App\Models\YakTask;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\CoOwner\SlackUserResolver;
use App\Services\RepoClarificationResolver;
use App\Services\TaskLogger;
use App\Services\Threads\ThreadLiveQuestions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Handles Slack's Interactivity & Shortcuts webhook — fires when a
 * user clicks a button inside one of Yak's messages. The only
 * interactive elements are clarification option buttons and the co-owner
 * gate's Approve, Reject and Withdraw buttons and the early warning's co-owner
 * picker and decline button (all queued, answered at once).
 * Clicking a clarification button submits the clicked option through ClarificationAnswerSubmitter with the
 * selected option as the reply text, so the flow reaches Claude
 * identically to a thread-reply answer. Clicks from guests and Slack Connect
 * users in other organizations are ignored.
 */
class InteractiveWebhookController extends Controller
{
    use VerifiesWebhookSignature;

    public function __invoke(Request $request): JsonResponse
    {
        $this->verifySlackSignature($request);

        // Record receipt as soon as the signature checks out — the
        // health check uses this to detect a missing Interactivity
        // request URL on the Slack side. We record before further
        // payload validation so even a future button type counts.
        InteractivityTracker::recordReceived();

        $payload = json_decode((string) $this->extractPayload($request), true);

        if (! is_array($payload) || ($payload['type'] ?? '') !== 'block_actions') {
            return response()->json(['ok' => true]);
        }

        // Slack wants an answer within three seconds; the sender lookup and the follow-up post to `response_url` run in the job.
        ProcessWebhookJob::dispatch(self::class, 'processPayload', [], [$payload]);

        return response()->json(['ok' => true]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function processPayload(Request $request, array $payload): JsonResponse
    {
        $isAllowed = app(SenderPolicy::class)->isAllowed(
            (string) ($payload['user']['id'] ?? ''),
            (string) ($payload['user']['team_id'] ?? ''),
        );

        if (! $isAllowed) {
            return response()->json(['ok' => true, 'skipped' => 'not_workspace_member']);
        }

        /** @var array<int, array<string, mixed>> $actions */
        $actions = $payload['actions'] ?? [];
        $action = $actions[0] ?? null;

        if (! is_array($action)) {
            return response()->json(['ok' => true]);
        }

        $actionId = (string) ($action['action_id'] ?? '');

        if (in_array($actionId, [CoOwnerBlocks::APPROVE_ACTION_ID, CoOwnerBlocks::REJECT_ACTION_ID, CoOwnerBlocks::WITHDRAW_ACTION_ID], true)) {
            ApplyCoOwnerDecisionJob::dispatch(
                (int) ($action['value'] ?? 0),
                (string) ($payload['user']['id'] ?? ''),
                $actionId,
                (string) ($payload['response_url'] ?? ''),
            );

            return response()->json(['ok' => true]);
        }

        $earlyWarningAction = CoOwnerBlocks::parseEarlyWarningAction($actionId);

        if ($earlyWarningAction !== null) {
            $isTag = $earlyWarningAction['kind'] === 'tag';

            ApplyEarlyWarningChoiceJob::dispatch(
                $earlyWarningAction['taskId'],
                (string) ($payload['user']['id'] ?? ''),
                $isTag ? CoOwnerBlocks::TAG_ACTION_PREFIX : CoOwnerBlocks::DECLINE_ACTION_PREFIX,
                $isTag ? (string) ($action['selected_user'] ?? '') : null,
                (string) ($payload['response_url'] ?? ''),
                (string) ($payload['channel']['id'] ?? '') ?: null,
                (string) ($payload['container']['message_ts'] ?? $payload['message']['ts'] ?? '') ?: null,
            );

            return response()->json(['ok' => true]);
        }

        if (! str_starts_with($actionId, BlockFormatter::CLARIFY_ACTION_ID)) {
            return response()->json(['ok' => true]);
        }

        $button = BlockFormatter::parseClarificationButtonValue((string) ($action['value'] ?? ''));
        $optionText = $button['label'];

        $task = YakTask::find($button['taskId']);

        if ($task === null || $task->status !== TaskStatus::AwaitingClarification) {
            return response()->json(['ok' => true]);
        }

        $isRepoChoice = RepoClarificationResolver::awaitingRepoChoice($task);

        if (! $isRepoChoice && ! $this->isForPendingQuestion($task, $button['questionId'])) {
            TaskLogger::info($task, 'Clarification button ignored: it belongs to an earlier round', ['option' => $optionText]);

            return response()->json(['ok' => true]);
        }

        $slackUserId = (string) ($payload['user']['id'] ?? '');
        $person = $slackUserId === '' ? null : app(SlackUserResolver::class)->userFor($slackUserId);

        // A button in a thread someone cannot see answers nothing, so a click never shows that the thread exists.
        if (! RepositoryEntryReply::mayReply($person, $task)) {
            return response()->json(['ok' => true, 'skipped' => 'no_access']);
        }

        TaskLogger::info($task, 'Clarification received via button', ['option' => $optionText]);

        // Slack hides the click feedback after a moment but doesn't
        // otherwise update the message, so a successful click looks
        // identical to one that went nowhere. Replace the original
        // (button-bearing) message in-place via response_url so the
        // user gets immediate confirmation, but only once the click
        // resolved the question: the resolver flips a repo choice's
        // status synchronously, and the submitter reports whether it
        // accepted the answer.
        if ($isRepoChoice) {
            RepoClarificationResolver::resolve($task, $optionText, picker: $person);
            $resolved = $task->fresh()?->status !== TaskStatus::AwaitingClarification;
        } else {
            $name = UserNameResolver::resolve($slackUserId);
            $resolved = app(ClarificationAnswerSubmitter::class)->submitReply($task, $optionText, $name ?? 'Slack user', 'slack', $person);

            // A held step keeps the answer from Claude for now, so it waits in the queue like a typed reply. The buttons
            // stay until Slack replaces them, so a second click finds the answer already waiting.
            if (! $resolved && ! ThreadLiveQuestions::mayReachClaude($task, $person, 'slack')) {
                $isWaiting = PendingSteeringMessage::waitingFor($task)->contains(fn (PendingSteeringMessage $message): bool => $message->source === 'slack' && $message->text === $optionText && $message->author_name === $name);

                if (! $isWaiting) {
                    PendingSteeringMessage::queueFor($task, $optionText, 'slack', authorName: $name, authorUserId: $person?->id);
                }

                $resolved = true;
            }
        }

        if ($resolved) {
            $this->ackClick(
                responseUrl: (string) ($payload['response_url'] ?? ''),
                optionText: $optionText,
            );
        }

        return response()->json(['ok' => true]);
    }

    /**
     * A structured-question button answers only the single question pending
     * now; a button left over from an earlier round carries another id.
     */
    private function isForPendingQuestion(YakTask $task, ?string $questionId): bool
    {
        $pending = $task->pendingClarificationQuestions();

        return $questionId !== null && count($pending) === 1 && $pending[0]->id === $questionId;
    }

    /**
     * Replace the original message containing the clicked button with
     * a short confirmation. response_url is a one-shot Slack-issued
     * webhook bound to the originating message; posting `replace_original`
     * swaps in new text and drops the now-stale buttons.
     */
    private function ackClick(string $responseUrl, string $optionText): void
    {
        if ($responseUrl === '' || $optionText === '') {
            return;
        }

        try {
            Http::timeout(3)->post($responseUrl, [
                'replace_original' => true,
                'text' => "Got it — `{$optionText}` 🐃",
            ]);
        } catch (ConnectionException) {
            // Best-effort feedback. The dispatched job will still run
            // and post its normal lifecycle notifications.
        }
    }

    /**
     * Slack Interactivity posts `payload={url-encoded json}` as
     * form-urlencoded data. In production Laravel parses it into
     * $request->input() automatically, but tests that inject the raw
     * body via call(content:) don't get that wiring, so we fall back
     * to parse_str over the raw content.
     */
    private function extractPayload(Request $request): string
    {
        $payload = (string) $request->input('payload', '');

        if ($payload !== '') {
            return $payload;
        }

        parse_str($request->getContent(), $parsed);

        return (string) ($parsed['payload'] ?? '');
    }

    private function verifySlackSignature(Request $request): void
    {
        $timestamp = $request->header('X-Slack-Request-Timestamp', '');
        $basestring = "v0:{$timestamp}:{$request->getContent()}";

        $this->verifyWebhookSignature(
            $request,
            (string) config('yak.channels.slack.signing_secret'),
            'X-Slack-Signature',
            prefix: 'v0=',
            payload: $basestring,
        );
    }
}
