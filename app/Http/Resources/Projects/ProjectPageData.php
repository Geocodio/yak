<?php

namespace App\Http\Resources\Projects;

use App\Enums\ThreadStatus;
use App\Http\Resources\Redesign\ThreadOpenQuestionsData;
use App\Http\Resources\ThreadQuestionData;
use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\ProjectFile;
use App\Models\ProjectPin;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Projects\LinearProjects;
use App\Services\Projects\ProjectFiles;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadList;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * The page of one project. A thread or a file from a repository that the viewer cannot open on GitHub is only counted:
 * neither its name nor its words are sent. The array shape is the source of truth for `ProjectPage` in
 * `resources/js/types/projects.ts`.
 *
 * @phpstan-import-type ProjectRef from ProjectRefData
 * @phpstan-import-type ProjectFileRef from ProjectFileData
 *
 * @phpstan-type ProjectAsk array{kind: 'reply'|'question', threadId: string, id: string, text: string, options: list<string>}
 */
final class ProjectPageData
{
    private const int DONE_LIMIT = 50;

    /**
     * @return array<string, mixed>
     */
    public static function for(Project $project, User $viewer): array
    {
        $threads = fn () => Thread::query()->withoutVisibilityScope()->visibleTo($viewer)->whereNull('threads.parent_thread_id')->where('threads.project_id', $project->id);
        $open = $threads()->where('threads.status', ThreadStatus::Open)->orderByDesc('threads.created_at')->orderByDesc('threads.id')->get();
        $startedThreads = $open->keyBy('public_id');
        $askingIds = self::idsWithQuestion($open);
        $rows = [];

        foreach (ThreadList::rowsFor($viewer, array_values($open->map(fn (Thread $thread): int => $thread->id)->all()), 'open') as $row) {
            $thread = $startedThreads->get($row['id']);

            if ($thread !== null) {
                $rows[] = [...$row, 'startedAt' => $thread->created_at?->toIso8601String(), 'ask' => isset($askingIds[$thread->id]) ? self::ask($thread, $viewer) : null];
            }
        }

        usort($rows, fn (array $a, array $b): int => [$b['startedAt'], $b['id']] <=> [$a['startedAt'], $a['id']]);
        $closed = fn () => $threads()->where('threads.status', ThreadStatus::Closed);
        $totalCount = Thread::query()->withoutGlobalScopes()->where('project_id', $project->id)->whereNull('parent_thread_id')->count();
        $files = $project->files()->with('thread')->get();
        $openFiles = app(ProjectFiles::class)->openableBy($viewer, $files);
        $visibleIds = $threads()->pluck('threads.id')->flip();
        $closedCount = $closed()->count();

        return [
            'project' => [
                ...ProjectRefData::for($project),
                'isPinned' => ProjectPin::query()->where('user_id', $viewer->id)->where('project_id', $project->id)->exists(),
                'linear' => $project->linear_project_id === null ? null : ['number' => $project->linear_number, 'name' => $project->linear_name, 'url' => $project->linear_url],
                'closed' => $project->closed_at === null ? null : [
                    'at' => $project->closed_at->toIso8601String(),
                    'reason' => $project->close_reason,
                    'byName' => self::nameFor($project->closedBy, $viewer),
                ],
                'reopened' => self::reopened($project, $viewer),
                'instructions' => $project->instructions,
                'instructionsByName' => self::nameFor($project->instructionsBy, $viewer),
                'instructionsChangedAt' => $project->instructions_changed_at?->toIso8601String(),
            ],
            'threads' => $rows,
            'closedThreads' => array_values($closed()->orderByDesc('threads.closed_at')->limit(self::DONE_LIMIT)->get()->map(fn (Thread $thread): array => [
                'id' => $thread->public_id,
                'title' => Str::limit($thread->title, 120),
                'closedAt' => $thread->closed_at?->toIso8601String(),
            ])->all()),
            'closedThreadCount' => $closedCount,
            'hiddenThreadCount' => max(0, $totalCount - $open->count() - $closedCount),
            'files' => array_values($openFiles->sortByDesc('updated_at')->map(fn (ProjectFile $file): array => [
                ...ProjectFileData::for($file, $project->public_id),
                // The threads that cannot be opened stay without a name.
                'fromTitle' => $file->thread_id !== null && $visibleIds->has($file->thread_id) ? $file->thread?->title : null,
                'isSecondVersion' => $file->kept_beside_file_id !== null,
            ])->all()),
            'hiddenFileCount' => $files->count() - $openFiles->count(),
            'decisions' => self::decisions($project, $viewer),
            'linearFailingSince' => $project->linear_project_id === null ? null : LinearProjects::failingSince()?->toIso8601String(),
            'isLinearConnected' => app(LinearProjects::class)->isConnected(),
            'start' => self::start($open->first(), $viewer),
        ];
    }

    /**
     * The decisions, the newest first. Their text is for everyone; the name of a thread only for who can open it.
     *
     * @return list<array{id: string, text: string, at: string, byName: string|null, thread: array{id: string, title: string}|null, isFromHiddenThread: bool}>
     */
    public static function decisions(Project $project, User $viewer): array
    {
        $decisions = $project->decisions()->with(['user:id,name', 'thread'])->get();
        $threadIds = $decisions->pluck('thread_id')->filter()->unique()->all();
        $visible = $threadIds === [] ? collect() : Thread::query()->withoutVisibilityScope()->visibleTo($viewer)->whereIn('threads.id', $threadIds)->pluck('threads.id')->flip();

        return array_values($decisions->reverse()->map(fn (ProjectDecision $decision): array => [
            'id' => $decision->public_id,
            'text' => $decision->text,
            'at' => $decision->created_at->toIso8601String(),
            'byName' => self::nameFor($decision->user, $viewer),
            'thread' => $decision->thread !== null && $visible->has($decision->thread->id) ? ['id' => $decision->thread->public_id, 'title' => $decision->thread->title] : null,
            'isFromHiddenThread' => $decision->thread !== null && ! $visible->has($decision->thread->id),
        ])->all());
    }

    /** The first name, or "you". */
    public static function nameFor(?User $user, User $viewer): ?string
    {
        return $user === null ? null : ($user->is($viewer) ? 'you' : Str::before($user->name, ' '));
    }

    /**
     * What opened a closed project again, while Undo can still close it.
     *
     * @return array{cause: string, byName: string|null, at: string, thread: array{id: string, title: string}|null}|null
     */
    private static function reopened(Project $project, User $viewer): ?array
    {
        $reopened = $project->reopened;

        if ($reopened === null || $project->isClosed()) {
            return null;
        }

        $thread = $reopened['threadId'] === null ? null : Thread::query()->withoutVisibilityScope()->visibleTo($viewer)->whereKey($reopened['threadId'])->first();

        return [
            'cause' => $reopened['cause'],
            'byName' => self::nameFor($reopened['userId'] === null ? null : User::query()->find($reopened['userId']), $viewer),
            'at' => $reopened['at'],
            'thread' => $thread === null ? null : ['id' => $thread->public_id, 'title' => $thread->title],
        ];
    }

    /**
     * The threads that can have a question: on their newest task, or at the end of a reply of theirs or of a sub-thread.
     * Two queries for all of them, because the page is read again and again while it is open.
     *
     * @param  Collection<int, Thread>  $threads
     * @return array<int, true>
     */
    private static function idsWithQuestion(Collection $threads): array
    {
        $ids = $threads->modelKeys();
        $newest = YakTask::query()->withoutGlobalScopes()->selectRaw('max(id)')->whereIn('thread_id', $ids)->groupBy('thread_id');

        return array_fill_keys([
            ...YakTask::query()->withoutGlobalScopes()->whereIn('id', $newest)->get()->filter(fn (YakTask $task): bool => $task->hasOpenQuestion())->pluck('thread_id')->all(),
            ...$threads->filter(fn (Thread $thread): bool => filled($thread->open_questions))->modelKeys(),
            ...Thread::query()->withoutGlobalScopes()->whereIn('root_thread_id', $ids)->whereNotNull('open_questions')->pluck('root_thread_id')->all(),
        ], true);
    }

    /**
     * The question of the thread that one press answers: it is the only one that is open, and it offers its answers.
     *
     * @return ProjectAsk|null
     */
    private static function ask(Thread $thread, User $viewer): ?array
    {
        $question = ThreadQuestionData::for($thread);

        if ($question !== null) {
            $only = count($question['questions']) === 1 ? $question['questions'][0] : null;
            $needsThePage = $only === null || $only['multiSelect'] || $only['context'] !== [] || array_any($only['options'], fn (array $option): bool => $option['attachments'] !== [] || $option['previewHtml'] !== null);

            return $only === null ? null : ['kind' => 'question', 'threadId' => $thread->public_id, 'id' => $only['id'], 'text' => $only['question'], 'options' => $needsThePage ? [] : array_column($only['options'], 'label')];
        }

        $cards = array_values(array_filter(ThreadOpenQuestionsData::for($thread, $viewer), fn (array $card): bool => $card['canAnswer'] && $card['forName'] === null));

        if ($cards === []) {
            return null;
        }

        $only = count($cards[0]['questions']) === 1 ? $cards[0]['questions'][0] : null;

        return ['kind' => 'reply', 'threadId' => $cards[0]['threadId'], 'id' => $cards[0]['id'], 'text' => $only['text'] ?? $cards[0]['questions'][0]['text'], 'options' => $only['options'] ?? []];
    }

    /**
     * Where the box starts the next thread: the repository of the newest thread here, else the one the person used last.
     *
     * @return array{repo: string|null, repositories: list<array{slug: string, name: string}>, workspace: string}
     */
    private static function start(?Thread $newest, User $viewer): array
    {
        $people = app(RepositoryPeople::class);
        $repositories = Repository::selectable()->where('is_active', true)->orderBy('slug')->get()->filter(fn (Repository $repository): bool => $people->canSee($viewer, $repository));
        $workspace = Repository::workspace()->slug;
        $candidates = [$newest?->repo, $viewer->last_thread_picks['repo'] ?? null, $repositories->firstWhere('is_default', true)?->slug];

        return [
            'repo' => array_find($candidates, fn (?string $slug): bool => $slug !== null && ($slug === $workspace || $repositories->contains('slug', $slug))) ?? $workspace,
            'repositories' => array_values($repositories->map(fn (Repository $repository): array => ['slug' => $repository->slug, 'name' => $repository->name])->all()),
            'workspace' => $workspace,
        ];
    }
}
