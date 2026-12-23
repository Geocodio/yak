<?php

namespace App\Mcp\Tools;

use App\Enums\ThreadState;
use App\Mcp\ThreadReadAccess;
use App\Mcp\ThreadText;
use App\Mcp\ToolCaller;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Stacks\StackListing;
use App\Services\Threads\ThreadList;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('find_threads')]
#[Description('Find earlier threads in this project, for example to see whether the work was done before. Read only; you see only threads the person of this turn can open. query is a few words of the title, a pull request (its link or #123) or an issue key; every word must match, so use few. state is open, closed, failed or waiting. At most 20 results. Follow with read_thread for one result.')]
class FindThreads extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Words in any order, a pull request as #123 or its URL, or an issue key such as ABC-12.'),
            'state' => $schema->string()->enum(['open', 'closed', 'failed', 'waiting']),
            'for_you' => $schema->string()->enum(array_column(ThreadState::cases(), 'value'))->description('Only threads in this state for you, as your sidebar groups them.'),
            'limit' => $schema->integer()->min(1)->max(20),
        ];
    }

    private const CANDIDATES = 200;

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $limit = max(1, min(20, (int) ($request->get('limit') ?? 10)));
        $query = is_string($request->get('query')) ? trim($request->get('query')) : '';
        $state = is_string($request->get('state')) ? $request->get('state') : null;
        $forYou = ThreadState::tryFrom((string) $request->get('for_you'));
        $callingRoot = $caller->thread?->rootThread();

        $candidates = Thread::query()->withoutGlobalScopes()->whereNull('root_thread_id')
            ->when($callingRoot, fn (Builder $threads, Thread $root) => $threads->whereKeyNot($root->id))
            ->tap(fn (Builder $threads) => $this->matching($threads, $query))
            ->orderByDesc('last_activity_at')->orderByDesc('id')
            ->limit(self::CANDIDATES)->get();

        $lines = [];

        foreach ($candidates as $candidate) {
            if (! ThreadReadAccess::mayRead($caller->person, $caller->thread, $candidate) || ! $this->matchesState($candidate, $state)) {
                continue;
            }

            // ponytail: one list row per hit, at most 20 shown; batch through ThreadList::for if the limit grows.
            $viewerState = ThreadState::tryFrom((string) (($caller->person === null ? null : ThreadList::rowFor($caller->person, $candidate))['viewerState'] ?? ''));

            if ($forYou !== null && $viewerState !== $forYou) {
                continue;
            }

            // The text of an idea goes on into a build. A title counts as such text, and a search must not make the idea
            // remember every repository it finds, so it shows a title only from the repositories the idea already knows.
            $title = $callingRoot?->is_idea === true && ! app(RepositoryPeople::class)->coversRepositories($callingRoot, $candidate)
                ? '(read_thread shows the title)'
                : ThreadText::oneLine($candidate->title !== '' ? $candidate->title : $candidate->name);
            $lines[] = $candidate->public_id . ' | ' . $title . ' | ' . StackListing::state($candidate) . ' | ' . ($viewerState?->label() ?? 'unknown') . ' | ' . ($candidate->repo ?? 'no repository') . ' | ' . ($candidate->last_activity_at?->toDateString() ?? 'no activity') . ' | ' . (ThreadText::pullRequests($candidate) ?: 'none');

            if (count($lines) === $limit) {
                break;
            }
        }

        if ($lines === []) {
            return Response::text(ThreadText::answer('No threads found.' . ($query === '' ? '' : ' Every word must be in the title, or be the number or link of a pull request, or an issue key. Try fewer words.')));
        }

        return Response::text(ThreadText::answer("id | title | state | for you | repository | last activity | pull requests\n" . implode("\n", $lines)));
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

    private function matchesState(Thread $thread, ?string $state): bool
    {
        return match ($state) {
            'open' => $thread->isOpen(),
            'closed' => ! $thread->isOpen(),
            'failed', 'waiting' => StackListing::state($thread) === $state,
            default => true,
        };
    }
}
