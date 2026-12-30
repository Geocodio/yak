<?php

namespace App\Http\Controllers\Projects;

use App\DataTransferObjects\LinearProjectSnapshot;
use App\Enums\ProjectMoveCause;
use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Jobs\Projects\DeliverProjectFilesJob;
use App\Models\ActionRun;
use App\Models\Artifact;
use App\Models\Project;
use App\Models\ProjectMove;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Projects\LinearProjects;
use App\Services\Projects\ProjectCreator;
use App\Services\Projects\ProjectFiles;
use App\Services\Projects\ProjectMoves;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The project of one thread: a person moves it, takes the move back, or answers whether their private thread may move.
 */
class ThreadProjectController extends Controller
{
    use AnswersProjectActions;

    public function __construct(private readonly ProjectMoves $moves, private readonly ProjectCreator $projects) {}

    /**
     * Moves the thread to a project; without one it leaves its project. `seen` is the project that the person saw on it.
     * `linear_project` names one that is only in Linear, and Yak makes a project for it.
     */
    public function update(Request $request, Thread $thread, LinearProjects $linear): RedirectResponse
    {
        $request->validate(['project' => ['nullable', 'string', 'size:8'], 'seen' => ['sometimes', 'nullable', 'string', 'size:8'], 'linear_project' => ['sometimes', 'string', 'max:64']]);
        $user = $this->person($request);
        $target = $request->filled('project') ? $this->project($request->string('project')->toString()) : null;
        $seen = $request->has('seen') ? ($request->filled('seen') ? (int) Project::query()->where('public_id', $request->string('seen'))->value('id') : null) : false;

        if ($request->filled('linear_project')) {
            $snapshot = $linear->find($user, $request->string('linear_project')->toString()) ?? throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, 'Yak does not see that project in Linear now. Try again.');

            return $this->allowed(fn (): RedirectResponse => $this->movedToLinear($snapshot, $thread, $user, $linear, $seen));
        }

        return $this->allowed(fn (): RedirectResponse => $this->moved($this->moves->move($thread, $target, $user, $seen), $target));
    }

    /**
     * "Make this thread a project". The thread goes on as before, and its shared files belong to the project too.
     */
    public function make(Request $request, Thread $thread, ProjectFiles $files): RedirectResponse
    {
        $request->validate(['name' => ['required', 'string', 'max:100']], ['name.required' => 'Give the project a name.', 'name.max' => 'A name has 100 characters at most.']);
        $user = $this->person($request);

        return $this->allowed(function () use ($request, $thread, $files, $user): RedirectResponse {
            $move = null;
            $project = $this->projects->create($request->string('name')->toString(), $user, function (Project $made) use ($thread, $user, &$move): void {
                $move = $this->moves->move($thread, $made, $user, cause: ProjectMoveCause::Make, hasCreatedProject: true);
            });
            $root = $thread->rootThread()->refresh();
            $left = [];

            foreach (Artifact::query()->shared()->whereIn('yak_task_id', $root->tasks()->withoutGlobalScopes()->select('id'))->orderBy('id')->get()->keyBy('filename') as $artifact) {
                // A file that cannot be copied stays with the thread; the project exists either way.
                // A refusal is not logged: it has the name of the file, and that name can hold a key.
                if (rescue(fn () => $files->give($root, $artifact, by: $user, isQuiet: true), report: fn (Throwable $exception): bool => ! $exception instanceof ThreadActionRefused) === null) {
                    $left[] = $artifact->filename;
                }
            }

            $names = count($left) > 5 ? [...array_slice($left, 0, 4), (count($left) - 4) . ' more'] : $left;

            return redirect()->route('projects.show', [$project, 'made' => 1])
                ->with('success', "{$project->name} is a project now." . ($move?->was_private ? ' Everyone on the team sees the thread.' : '') . ($left === [] ? '' : ' These files stay in the thread only: ' . Arr::join($names, ', ', ' and ') . '.'))
                ->with('flashUndo', route('projects.moves.undo', $move));
        });
    }

    /**
     * "Use it in Yak": a project for the Linear project of the thread's newest ticket. The other open threads that belong
     * there join too.
     */
    public function useLinear(Request $request, Thread $thread, LinearProjects $linear): RedirectResponse
    {
        $user = $this->person($request);
        $root = $thread->rootThread();
        $row = ThreadLinearIssue::query()->where('thread_id', $root->id)->latest('id')->first();

        if ($row?->linear_project_id === null || ! $row->is_linear_project_offered) {
            throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, 'The ticket is in no open Linear project any more.');
        }

        $snapshot = $linear->find($user, $row->linear_project_id) ?? new LinearProjectSnapshot($row->linear_project_id, (string) $row->linear_project_name, null, null);

        return $this->allowed(fn (): RedirectResponse => $this->movedToLinear($snapshot, $root, $user, $linear));
    }

    public function answer(Request $request, ProjectMove $move): RedirectResponse
    {
        $request->validate(['allow' => ['required', 'boolean']]);

        return $this->allowed(function () use ($request, $move): RedirectResponse {
            $answered = $this->moves->answer($move, $this->person($request), $request->boolean('allow'));

            return $request->boolean('allow') ? $this->moved($answered, $answered->toProject) : $this->done('The thread stays private, and its ticket stays where it is in Linear.');
        });
    }

    public function undo(Request $request, ProjectMove $move): RedirectResponse
    {
        $user = $this->person($request);

        return $this->allowed(function () use ($move, $user): RedirectResponse {
            $undone = $this->moves->undo($move, $user);
            $message = $undone->was_private && $undone->from_project_id === null ? 'The thread is private again. It and its files are out of the project.' : 'The thread is back where it was.';
            $isProjectGone = $undone->to_project_id === null || Project::query()->whereKey($undone->to_project_id)->doesntExist();

            return $isProjectGone && $undone->has_created_project
                ? redirect()->route('threads.show', $undone->thread()->firstOrFail())->with('success', $message)
                : $this->done($message);
        });
    }

    public function undoBatch(Request $request, string $batch): RedirectResponse
    {
        $project = ProjectMove::query()->where('batch', $batch)->whereNotNull('to_project_id')->first()?->toProject;
        ['undone' => $undone, 'skipped' => $skipped] = $this->moves->undoBatch($batch, $this->person($request));
        $message = match (true) {
            $undone === 0 && $skipped === 0 => 'There is nothing to take back any more.',
            $skipped === 0 => 'The threads are back where they were.',
            default => "{$undone} " . ($undone === 1 ? 'thread is' : 'threads are') . " back. {$skipped} moved again since, so Yak left " . ($skipped === 1 ? 'it' : 'them') . ' there.',
        };

        // The page that the person is on goes away with the project that the moves had made.
        return $project !== null && $project->newQuery()->whereKey($project->id)->doesntExist() && Str::before(url()->previous(), '?') === route('projects.show', $project)
            ? redirect()->route('projects.index')->with('success', $message)
            : $this->done($message);
    }

    /** "Try again" for the project files that did not open in the sandbox of the thread. */
    public function deliverFiles(Request $request, Thread $thread): RedirectResponse
    {
        ActionRuns::startAndDispatch($thread, DeliverProjectFilesJob::KIND, $this->person($request), fn (ActionRun $run) => DeliverProjectFilesJob::dispatch($run->id, $thread->id));

        return back();
    }

    private function movedToLinear(LinearProjectSnapshot $snapshot, Thread $thread, User $user, LinearProjects $linear, int|null|false $seen = false): RedirectResponse
    {
        return DB::transaction(function () use ($snapshot, $thread, $user, $linear, $seen): RedirectResponse {
            $project = $this->projects->forLinear($snapshot, $user);
            $isNew = $project->wasRecentlyCreated;
            $batch = $isNew ? (string) Str::uuid() : null;
            $move = $this->moves->move($thread, $project, $user, $seen, batch: $batch, hasCreatedProject: $isNew);
            $joined = $batch === null ? null : $linear->bringThreadsIn($project, $user, $batch);

            return $joined === null || $joined['joined'] === 0
                ? $this->moved($move, $project)
                : $this->done($this->movedSentence($move, $project) . ' ' . $this->joinedSentence($joined, 'more'), route('projects.moves.undo-batch', $batch));
        }, attempts: 3);
    }

    private function project(string $publicId): Project
    {
        return Project::query()->where('public_id', $publicId)->first()
            ?? throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, 'That project does not exist any more.');
    }

    private function moved(ProjectMove $move, ?Project $target): RedirectResponse
    {
        return $this->done($this->movedSentence($move, $target), route('projects.moves.undo', $move));
    }

    private function movedSentence(ProjectMove $move, ?Project $target): string
    {
        return match (true) {
            $target === null => 'The thread is in no project now.',
            $move->was_private => "Now in {$target->name}. Everyone on the team sees the thread.",
            default => "Now in {$target->name}.",
        };
    }
}
