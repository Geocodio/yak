<?php

namespace App\Channels\Slack;

use App\Ai\Agents\SlackReplyCheck;
use App\Enums\SlackReplyVerdict;
use App\Enums\TaskStatus;
use App\Facades\Telemetry;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\YakTask;
use App\Services\ClarificationMessage;
use App\Services\CoOwner\SlackUserResolver;
use App\Services\RepoClarificationResolver;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadLiveQuestions;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Decides who a message in a Slack thread with Yak work is for. A mention or a direct message is addressed to Yak. Any
 * other reply is a remark between colleagues unless it answers Yak's open question or a short check says it talks to
 * Yak. Remarks are kept as comments on the Yak thread, so Claude reads them as background and never acts on them.
 */
class ReplyGate
{
    private const MUTE_DAYS = 30;

    private const CONTEXT_ITEMS = 6;

    private const CONTEXT_CHARACTERS = 300;

    private const STOP_WORDS = ['stop', 'please stop', 'stop please', 'cancel', 'please cancel', 'cancel please'];

    /**
     * A mention event or a direct message: the message asks Yak for something.
     *
     * @param  array{type?: string, channel?: string, channel_type?: string}  $event
     */
    public function isAddressed(array $event): bool
    {
        return ($event['type'] ?? null) === 'app_mention'
            || ($event['channel_type'] ?? null) === 'im'
            || str_starts_with((string) ($event['channel'] ?? ''), 'D');
    }

    /**
     * Whether the text mentions Yak itself, as `<@BOTID>` or `<@BOTID|name>`.
     */
    public function mentionsYak(Request $request, string $text): bool
    {
        $pattern = $this->mentionPattern($request);

        return $pattern !== null && preg_match($pattern, $text) === 1;
    }

    public function withoutYakMention(Request $request, string $text): string
    {
        $pattern = $this->mentionPattern($request);

        return trim($pattern === null ? $text : (string) preg_replace($pattern, '', $text));
    }

    /**
     * What to do with a message in a thread that has Yak work. An addressed message is acted on unless it says stop. A
     * reply is answered when it answers Yak's open question, kept as a remark when the thread is muted, and otherwise
     * left to the check; a failed check never makes Yak answer a reply nobody addressed to it.
     *
     * @param  array{type?: string, channel?: string, channel_type?: string, thread_ts?: string, text?: string, user?: string}  $event
     * @param  Collection<int, YakTask>  $tasks  the Yak work of the thread
     */
    public function verdict(Request $request, array $event, Collection $tasks): SlackReplyVerdict
    {
        $isAddressed = $this->isAddressed($event);
        $text = $this->withoutYakMention($request, (string) ($event['text'] ?? ''));

        $openQuestion = $tasks->first(fn (YakTask $task): bool => $task->status === TaskStatus::AwaitingClarification || ThreadLiveQuestions::isOpen($task));
        $askedUserId = $openQuestion === null ? null : ($openQuestion->slack_follow_up_user_id ?: $openQuestion->slack_user_id);

        $isAnswer = ! $isAddressed && $askedUserId !== null && $askedUserId === ($event['user'] ?? null);

        // A bare "stop" between colleagues is not for Yak, so only these two senders skip the check.
        if (($isAddressed || $isAnswer) && in_array(Str::of($text)->lower()->replaceMatches('/[^\p{L}\p{N}\s]/u', '')->squish()->toString(), self::STOP_WORDS, true)) {
            return SlackReplyVerdict::Stop;
        }

        if ($isAnswer) {
            return SlackReplyVerdict::Respond;
        }

        $isMuted = $this->isMuted((string) ($event['channel'] ?? ''), (string) ($event['thread_ts'] ?? ''));

        if ($isMuted && ! $isAddressed) {
            return $this->record(SlackReplyVerdict::Silent, 'The thread is muted.', $isAddressed, $isMuted);
        }

        $result = SlackReplyCheck::make()->review(
            UserNameResolver::resolve($event['user'] ?? null) ?? 'A colleague',
            $text,
            $this->mentionsYak($request, (string) ($event['text'] ?? '')),
            $openQuestion === null ? null : $this->questionText($openQuestion),
            $this->recentConversation($tasks),
        );

        $verdict = $isAddressed
            ? ($result['verdict'] === SlackReplyVerdict::Stop ? SlackReplyVerdict::Stop : SlackReplyVerdict::Respond)
            : ($result['verdict'] ?? SlackReplyVerdict::Silent);

        return $this->record($verdict, $result['reason'], $isAddressed, $isMuted);
    }

    /**
     * Keeps a remark as a comment on the Yak thread of the newest task, once per Slack message.
     *
     * @param  array{channel?: string, ts?: string, text?: string, user?: string}  $event
     * @param  Collection<int, YakTask>  $tasks
     */
    public function keepAsComment(array $event, Collection $tasks): void
    {
        $threadId = $tasks->sortByDesc('id')->first()?->thread_id;
        $thread = $threadId === null ? null : Thread::query()->withoutGlobalScopes()->find($threadId);
        $userId = (string) ($event['user'] ?? '');
        $channel = (string) ($event['channel'] ?? '');
        $messageTs = (string) ($event['ts'] ?? '');

        if ($thread === null) {
            return;
        }

        app(ThreadComments::class)->add(
            $thread,
            $userId === '' ? null : app(SlackUserResolver::class)->userFor($userId),
            SlackMarkup::toMarkdown((string) ($event['text'] ?? ''))['text'],
            Uuid::uuid5(Uuid::NAMESPACE_URL, "slack:{$channel}:{$messageTs}")->toString(),
            UserNameResolver::resolve($userId) ?? 'A colleague',
        );
    }

    public function mute(string $channel, string $threadTs): void
    {
        // ponytail: lost on a cache clear; the check then decides again. Store it on the task row if that matters.
        Cache::put($this->muteKey($channel, $threadTs), true, now()->addDays(self::MUTE_DAYS));
    }

    public function lift(string $channel, string $threadTs): void
    {
        Cache::forget($this->muteKey($channel, $threadTs));
    }

    private function isMuted(string $channel, string $threadTs): bool
    {
        return Cache::has($this->muteKey($channel, $threadTs));
    }

    private function muteKey(string $channel, string $threadTs): string
    {
        return "slack-thread-muted:{$channel}:{$threadTs}";
    }

    private function record(SlackReplyVerdict $verdict, string $reason, bool $isAddressed, bool $isMuted): SlackReplyVerdict
    {
        Telemetry::feature('slack_reply_check', ['verdict' => $verdict->value, 'addressed' => $isAddressed, 'muted' => $isMuted], source: 'slack');
        Log::channel('yak')->info('Slack reply check', ['verdict' => $verdict->value, 'reason' => $reason]);

        return $verdict;
    }

    private function mentionPattern(Request $request): ?string
    {
        $botUserId = $request->input('authorizations.0.user_id') ?: app(SenderPolicy::class)->botUserId();

        return is_string($botUserId) && $botUserId !== '' ? '/<@' . preg_quote($botUserId, '/') . '(?:\|[^>]*)?>/' : null;
    }

    private function questionText(YakTask $task): string
    {
        $questions = collect($task->pendingClarificationQuestions())->map(fn ($question): string => $question->question)->implode("\n");

        return $questions !== '' ? $questions : (RepoClarificationResolver::awaitingRepoChoice($task) ? 'Which repo should I work in?' : ClarificationMessage::asked($task));
    }

    /**
     * The newest requests and results of the Slack thread and the newest comments of its Yak thread, oldest first.
     *
     * @param  Collection<int, YakTask>  $tasks
     */
    private function recentConversation(Collection $tasks): string
    {
        $lines = $tasks->sortByDesc('id')->take(self::CONTEXT_ITEMS)->map(fn (YakTask $task): array => [
            $task->created_at,
            ($task->author_name ?? 'Someone') . ' asked Yak: ' . $this->short((string) $task->description) . ' | Yak: ' . $this->short((string) ($task->result_summary ?: $task->status->value)),
        ]);

        $threadId = $tasks->sortByDesc('id')->first()?->thread_id;

        if ($threadId !== null) {
            $lines = $lines->concat(ThreadComment::query()->where('thread_id', $threadId)->latest('id')->limit(self::CONTEXT_ITEMS)->get()->map(fn (ThreadComment $comment): array => [
                $comment->created_at,
                "{$comment->author_name}: " . $this->short($comment->body),
            ]));
        }

        return $lines->sortBy(fn (array $line) => $line[0])->map(fn (array $line): string => $line[1])->implode("\n");
    }

    private function short(string $text): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $text)), self::CONTEXT_CHARACTERS);
    }
}
