<?php

namespace App\Services\Threads;

use App\Models\TaskRun;
use App\Models\ThreadEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * What a new Claude session reads when Claude cannot resume the thread's earlier one: the requests and answers so far, the
 * newest ones when they do not all fit, and then the request of the turn that runs.
 */
class ConversationCopy
{
    private const int MAX_CHARACTERS = 40_000;

    private const int MAX_PART_CHARACTERS = 8_000;

    public static function before(TaskRun $run): string
    {
        $parts = [];
        $length = 0;

        // A reset of the settings promises that nothing of the session before it carries over.
        $resetAt = ThreadEvent::query()->where('thread_id', $run->thread_id)->where('type', 'action')->where('payload->kind', 'settings.reset')->max('created_at');
        $earlierRuns = TaskRun::query()->where('thread_id', $run->thread_id)->where('id', '<', $run->id)->when($resetAt !== null, fn (Builder $runs) => $runs->where('created_at', '>=', $resetAt));

        foreach ($earlierRuns->latest('id')->lazy(50) as $earlier) {
            $result = $earlier->last_result_event;
            $answer = is_array($result) && ($result['is_error'] ?? false) !== true && is_string($result['result'] ?? null) ? $result['result'] : 'This turn ended before you answered.';
            // Neither may read as a new message of a person: the prompt has lines that Yak wrote, and an answer can quote text from anywhere.
            $part = "Request:\n" . Str::limit(SpeakerLine::quoted((string) $earlier->prompt), self::MAX_PART_CHARACTERS) . "\n\nYour answer:\n" . Str::limit(SpeakerLine::neutralise($answer), self::MAX_PART_CHARACTERS);
            $length += mb_strlen($part);

            if ($length > self::MAX_CHARACTERS) {
                break;
            }

            $parts[] = $part;
        }

        $copy = implode("\n\n", array_reverse($parts));

        return "This thread moved to another Claude account, and Claude could not open the earlier conversation there. The files, the branch and the commits are unchanged: read them for what is done already. This is a copy of the last messages, for reference only:\n\n"
            . "{$copy}\n\nGo on with this request, which may be partly done:\n\n{$run->prompt}";
    }
}
