<?php

namespace App\Services\Threads\Lookup;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Stacks\StackListing;
use App\Services\Stacks\StackResultBatcher;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadList;
use App\Services\Threads\YakToolRouter;
use App\Support\SecretRedactor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Serves `find_threads` and `read_thread` and passes every other tool to the router it wraps. A lookup sees what the
 * person of the running turn can open. A private thread is shown only when everybody who can see the current thread
 * can see it too, so a result never carries text to somebody who could not open its source.
 */
class ThreadLookupToolRouter implements YakToolRouter
{
    private const MAX_BYTES = 32 * 1024;

    private const CANDIDATES = 200;

    private const NOT_FOUND = 'There is no thread with that id that you may read.';

    public function __construct(private readonly YakToolRouter $inner) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        return match ($call->tool) {
            'find_threads' => $this->answer($this->find($thread, $call->input)),
            'read_thread' => $this->answerRead($thread, $call->input),
            default => $this->inner->handle($thread, $call),
        };
    }

    private function answer(string $text, ?Thread $source = null, ?Thread $reader = null): YakToolResult
    {
        $text = SecretRedactor::redact($text);
        $text = strlen($text) <= self::MAX_BYTES ? $text : mb_strcut($text, 0, self::MAX_BYTES) . "\n[Cut at 32 KB.]";

        return new YakToolResult(false, $source !== null && $reader !== null ? StackResultBatcher::marked($source, $reader, $text) : $text);
    }

    /**
     * The sentence of a limited thread is added after the cut, so a long answer keeps it.
     *
     * @param  array<string, mixed>  $input
     */
    private function answerRead(Thread $current, array $input): YakToolResult
    {
        $target = $this->readable($current, $input);

        return $target === null ? $this->answer(self::NOT_FOUND) : $this->answer($this->read($target, $input), $target, $current);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function find(Thread $current, array $input): string
    {
        $person = app(ActiveRequester::class)->for($current);
        $limit = max(1, min(20, (int) ($input['limit'] ?? 10)));
        $query = is_string($input['query'] ?? null) ? trim($input['query']) : '';
        $state = is_string($input['state'] ?? null) ? $input['state'] : null;
        $currentRoot = $current->rootThread();

        $candidates = Thread::query()->withoutGlobalScopes()->whereNull('root_thread_id')->whereKeyNot($currentRoot->id)
            ->tap(fn (Builder $threads) => $this->matching($threads, $query))
            ->orderByDesc('last_activity_at')->orderByDesc('id')
            ->limit(self::CANDIDATES)->get();

        $lines = [];

        foreach ($candidates as $candidate) {
            if (! $this->mayRead($person, $currentRoot, $candidate) || ! $this->matchesState($candidate, $state)) {
                continue;
            }

            $lines[] = $candidate->public_id . ' | ' . $this->oneLine($candidate->title !== '' ? $candidate->title : $candidate->name) . ' | ' . StackListing::state($candidate) . ' | ' . ($candidate->repo ?? 'no repository') . ' | ' . ($candidate->last_activity_at?->toDateString() ?? 'no activity') . ' | ' . ($this->pullRequests($candidate) ?: 'none');

            if (count($lines) === $limit) {
                break;
            }
        }

        if ($lines === []) {
            return 'No threads found.' . ($query === '' ? '' : ' Every word must be in the title, or be the number or link of a pull request, or an issue key. Try fewer words.');
        }

        return "id | title | state | repository | last activity | pull requests\n" . implode("\n", $lines);
    }

    /**
     * Keeps the main threads that match every word of the query, each word in the main thread or in one of its sub-threads.
     *
     * @param  Builder<Thread>  $threads
     */
    private function matching(Builder $threads, string $query): void
    {
        $query = (string) preg_replace(['~\S*github\.com/([\w.-]+/[\w.-]+)/pull/(\d+)\S*~i', '/\b(?:PR|pull request)\s*#?(\d+)/i'], ['$1#$2', '#$1'], $query);
        $words = array_filter(array_map(fn (string $word): string => trim($word, '"\'`.,:;()?'), preg_split('/\s+/', $query) ?: []), filled(...));

        foreach (array_slice($words, 0, 10) as $word) {
            $mentions = fn (Builder $match) => $this->mentioning($match, $word);
            $subThreads = Thread::query()->withoutGlobalScopes()->whereNotNull('root_thread_id')->where($mentions)->select('root_thread_id');
            $threads->where(fn (Builder $match) => $match->where($mentions)->orWhereIn('id', $subThreads));
        }
    }

    /**
     * @param  Builder<Thread>  $match
     */
    private function mentioning(Builder $match, string $word): void
    {
        $like = " like ? escape '" . ThreadList::LIKE_ESCAPE . "'";
        $pattern = ThreadList::likePattern($word);
        $match->whereRaw('lower(title)' . $like, [$pattern])->orWhereRaw('lower(name)' . $like, [$pattern])
            ->orWhereIn('id', YakTask::query()->withoutGlobalScopes()->where('external_id', $word)->whereNotNull('thread_id')->select('thread_id'));

        if (preg_match('~^(?:([\w.-]+/[\w.-]+)?#)?(\d{1,9})$~', $word, $found) === 1) {
            $match->orWhereIn('id', ThreadRepository::query()->where('pull_request_number', (int) $found[2])
                ->when($found[1] !== '', fn (Builder $repositories) => $repositories->where('pull_request_url', "https://github.com/{$found[1]}/pull/{$found[2]}"))
                ->select('thread_id'));
        }
    }

    /**
     * The links of the pull requests of a thread and its sub-threads.
     */
    private function pullRequests(Thread $thread): string
    {
        $family = Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->orWhere('root_thread_id', $thread->id)->select('id');

        return ThreadRepository::query()->whereIn('thread_id', $family)->whereNotNull('pull_request_url')->orderBy('id')->pluck('pull_request_url')->unique()->implode(', ');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function readable(Thread $current, array $input): ?Thread
    {
        $person = app(ActiveRequester::class)->for($current);
        $publicId = $input['thread'] ?? null;
        $target = is_string($publicId) ? Thread::query()->withoutGlobalScopes()->where('public_id', $publicId)->first() : null;

        if ($target === null || ! $this->mayRead($person, $current->rootThread(), $target) || ! app(ConnectionSensitivity::class)->carryInto($current, $target, $person)) {
            return null;
        }

        return $target;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function read(Thread $target, array $input): string
    {
        return match ($input['part'] ?? 'summary') {
            'messages' => $this->messages($target),
            'errors' => $this->errors($target),
            default => $this->summary($target),
        };
    }

    private function mayRead(?User $person, Thread $currentRoot, Thread $target): bool
    {
        $access = app(ThreadAccess::class);

        if (! app(ConnectionSensitivity::class)->mayCarryInto($currentRoot, $target)) {
            return false;
        }

        if (! $target->isPrivate()) {
            return true;
        }

        return $person !== null
            && $access->canSee($person, $target)
            && $access->peopleWhoCanSee($currentRoot)->get()->every(fn (User $reader): bool => $access->canSee($reader, $target));
    }

    private function matchesState(Thread $thread, ?string $state): bool
    {
        return match ($state) {
            'open' => $thread->isOpen(),
            'closed' => ! $thread->isOpen(),
            'failed', 'waiting' => StackListing::state($thread) === $state,
            default => true,
        };
    }

    private function summary(Thread $thread): string
    {
        $pullRequests = $this->pullRequests($thread);

        return implode("\n", array_filter([
            'Title: ' . $this->oneLine($thread->title !== '' ? $thread->title : $thread->name),
            'State: ' . StackListing::state($thread),
            'Repository: ' . ($thread->repo ?? 'none'),
            $thread->branch !== null ? 'Branch: ' . $thread->branch : null,
            $pullRequests !== '' ? 'Pull requests: ' . $pullRequests : null,
            $thread->current_step !== null ? 'Now: ' . $this->oneLine($thread->current_step) : null,
            $thread->result_summary !== null ? "Result:\n" . Str::limit($thread->result_summary, 4000) : null,
            $this->apiRequests($thread),
        ]));
    }

    /** The kept API requests with the status of their latest answer; never a body. */
    private function apiRequests(Thread $thread): ?string
    {
        $lines = [];

        foreach ($thread->apiRequests()->with('latestResponse')->latest('id')->limit(20)->get() as $request) {
            $response = $request->latestResponse;

            if ($response !== null) {
                $status = $response->status === null ? $response->state->value : (string) $response->status;
                $lines[] = $this->oneLine($request->name) . ' | ' . $response->method . ' ' . $this->oneLine($response->path) . ' | ' . $status . ($response->expected_status === null ? '' : ", expected {$response->expected_status}");
            }
        }

        return $lines === [] ? null : "API requests:\n" . implode("\n", $lines);
    }

    private function messages(Thread $thread): string
    {
        $rows = ThreadTurnMessage::query()->whereHas('taskRun', fn ($runs) => $runs->where('thread_id', $thread->id))
            ->where('text', '!=', '')->with('taskRun.driver')->latest('id')->limit(30)->get()->reverse();

        $lines = $rows->map(fn (ThreadTurnMessage $row): string => (in_array($row->source, PendingSteeringMessage::INTERNAL_SOURCES, true) ? 'Yak' : $row->author_name ?? $row->taskRun?->driver->name ?? 'Somebody') . ': ' . Str::limit((string) $row->text, 1000));

        return $lines->isEmpty() ? 'No messages.' : $lines->implode("\n\n");
    }

    private function errors(Thread $thread): string
    {
        $lines = [];

        if ($thread->blocked_reason !== null) {
            $lines[] = 'Blocked: ' . $thread->blocked_reason->value;
        }

        TaskRun::query()->where('thread_id', $thread->id)->whereNotNull('error_message')->latest('id')->limit(5)->get()
            ->each(function (TaskRun $run) use (&$lines): void {
                $lines[] = ($run->error_subtype ?? 'error') . ': ' . Str::limit((string) $run->error_message, 1000);
            });

        return $lines === [] ? 'No errors.' : implode("\n", $lines);
    }

    private function oneLine(string $text): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $text)), 160);
    }
}
