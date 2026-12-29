<?php

namespace App\Http\Controllers\Projects;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Jobs\Projects\CatchUpLinearProjectsJob;
use App\Models\Project;
use App\Services\Projects\LinearProjects;
use App\Services\Projects\ProjectCreator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The link between a project and a project in Linear. Linear itself is only read by jobs.
 */
class ProjectLinearController extends Controller
{
    use AnswersProjectActions;

    public function __construct(private readonly LinearProjects $linear) {}

    /** "Use in Yak": a project for a Linear project that Yak does not have yet, with the open threads that belong to it. */
    public function use(Request $request, ProjectCreator $projects): RedirectResponse
    {
        $user = $this->person($request);
        $linear = $this->linear->find($user, $request->string('linear_project')->toString()) ?? throw $this->unknown();
        [$project, $joined] = DB::transaction(function () use ($projects, $linear, $user): array {
            $project = $projects->forLinear($linear, $user);

            return [$project, $project->wasRecentlyCreated ? $this->linear->bringThreadsIn($project, $user) : ['batch' => '', 'joined' => 0]];
        });

        $response = redirect()->route('projects.show', $project);

        return $joined['joined'] === 0 ? $response : $response->with('success', $this->joinedSentence($joined['joined']))->with('flashUndo', route('projects.moves.undo-batch', $joined['batch']));
    }

    public function link(Request $request, Project $project): RedirectResponse
    {
        $user = $this->person($request);
        $linear = $this->linear->find($user, $request->string('linear_project')->toString()) ?? throw $this->unknown();
        $joined = $this->linear->link($project, $linear, $user);

        return $this->done(
            "Linked to {$linear->name} in Linear." . ($joined['joined'] === 0 ? '' : ' ' . $this->joinedSentence($joined['joined'])),
            $joined['joined'] === 0 ? null : route('projects.moves.undo-batch', $joined['batch']),
        );
    }

    public function unlink(Project $project): RedirectResponse
    {
        $this->linear->unlink($project);

        return $this->done('Not linked to Linear any more. Its threads stay here.');
    }

    /** "Try again" while Linear does not answer. */
    public function retry(): RedirectResponse
    {
        CatchUpLinearProjectsJob::dispatch();

        return $this->done('Yak asks Linear again now.');
    }

    private function joinedSentence(int $count): string
    {
        return $count . ' open ' . Str::plural('thread', $count) . ' joined.';
    }

    private function unknown(): ThreadActionRefused
    {
        return ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, 'Yak does not see that project in Linear now. Load the list again.');
    }
}
