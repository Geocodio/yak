<?php

namespace App\Http\Controllers\Projects;

use App\Enums\TaskMode;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Projects\ProjectMoves;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Ask for a roadmap": a thread in the project that writes the roadmap as a file of the project.
 */
class ProjectRoadmapController extends Controller
{
    use AnswersProjectActions;

    private const string REQUEST = <<<'TEXT'
        Make the roadmap of this project as one page, `Roadmap.html`, and add it to the project. When the project has a Roadmap.html already, bring that one up to date.

        Read the files, the instructions and the decisions of the project first. Then look at its threads with `find_threads` (`in_project`) and `read_thread`. Say only what you found there, and leave out what you do not know.

        The page shows the whole thing: what is there and what is missing. It has these parts, in this order. Leave out a part that would be empty.

        1. Where we stand: two or three sentences.
        2. What needs you: what waits for a person, each with a link to its thread.
        3. The whole thing: every part of the work as one picture, with what is done, in progress and missing.
        4. What changed: the latest results.
        5. What is next.

        Make it easy to read in light and in dark, and on a phone.
        TEXT;

    public function __invoke(Request $request, Project $project, ThreadStarter $threads, ProjectMoves $moves): RedirectResponse
    {
        $user = $this->person($request);

        try {
            $thread = $threads->start($user, Repository::workspace()->slug, TaskMode::Fix, self::REQUEST, null, null, claim: fn (YakTask $task) => $moves->startIn($task->thread()->firstOrFail(), $project, $user), title: "Roadmap of {$project->name}");
        } catch (ThreadAccountUnavailable $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Yak makes the roadmap now. It comes to the files of this project.')->with('flashLink', ['label' => 'Open the thread', 'href' => route('threads.show', $thread)]);
    }
}
