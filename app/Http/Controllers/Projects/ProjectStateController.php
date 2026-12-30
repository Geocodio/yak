<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectPin;
use App\Services\Projects\ProjectLifecycle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Closing a project and opening it again, and the pin that keeps it in one person's sidebar.
 */
class ProjectStateController extends Controller
{
    use AnswersProjectActions;

    public function __construct(private readonly ProjectLifecycle $lifecycle) {}

    public function close(Request $request, Project $project): RedirectResponse
    {
        $this->lifecycle->close($project, $this->person($request));
        $openCount = $project->threads()->withoutGlobalScopes()->where('status', 'open')->count();

        return $this->done(
            "{$project->name} is closed." . ($openCount === 0 ? '' : " Its {$openCount} open " . Str::plural('thread', $openCount) . ($openCount === 1 ? ' stays open.' : ' stay open.')),
            route('projects.open', [$project, 'undo' => 1]),
        );
    }

    public function open(Request $request, Project $project): RedirectResponse
    {
        $this->lifecycle->open($project, $this->person($request), $request->boolean('undo'));

        return $this->done("{$project->name} is open again.");
    }

    public function undoOpen(Project $project): RedirectResponse
    {
        $this->lifecycle->undoOpen($project);

        return $this->done("{$project->name} is closed again.");
    }

    public function pin(Request $request, Project $project): RedirectResponse
    {
        ProjectPin::query()->createOrFirst(['user_id' => $this->person($request)->id, 'project_id' => $project->id]);

        return back();
    }

    public function unpin(Request $request, Project $project): RedirectResponse
    {
        ProjectPin::query()->where('user_id', $this->person($request)->id)->where('project_id', $project->id)->delete();

        return back();
    }
}
