<?php

namespace App\Http\Controllers\Projects;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\StoreProjectRequest;
use App\Http\Requests\Projects\UpdateProjectRequest;
use App\Http\Resources\Projects\ProjectListData;
use App\Http\Resources\Projects\ProjectPageData;
use App\Models\Project;
use App\Services\Projects\ProjectCreator;
use App\Services\Projects\ProjectLifecycle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    use AnswersProjectActions;

    public function index(Request $request): Response
    {
        return Inertia::render('Projects/Index', ProjectListData::for($this->person($request), $request->boolean('retry')));
    }

    /** The same list for the menus that pick a project. */
    public function list(Request $request): JsonResponse
    {
        return response()->json(ProjectListData::for($this->person($request), $request->boolean('retry')));
    }

    public function show(Request $request, Project $project): Response
    {
        return Inertia::render('Projects/Show', ProjectPageData::for($project, $this->person($request)));
    }

    public function store(StoreProjectRequest $request, ProjectCreator $projects): RedirectResponse
    {
        return redirect()->route('projects.show', $projects->create($request->validated('name'), $this->person($request)));
    }

    public function update(UpdateProjectRequest $request, Project $project, ProjectCreator $projects): RedirectResponse
    {
        $user = $this->person($request);

        if ($request->has('name')) {
            $projects->rename($project, $request->validated('name'));
            ProjectLifecycle::tellThreads($project);

            return $this->done('Renamed.');
        }

        // Two people who write at the same time: the second one sees the text of the first before it is replaced.
        $isSaved = Project::query()->whereKey($project->id)
            ->where('instructions_changed_at', $project->instructions_changed_at)
            ->when($request->changedAt() !== $project->instructions_changed_at?->toIso8601String(), fn ($query) => $query->whereRaw('1 = 0'))
            ->update(['instructions' => $request->validated('instructions'), 'instructions_by_user_id' => $user->id, 'instructions_changed_at' => now()]);

        if ($isSaved === 0) {
            throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, 'Somebody changed the instructions a moment ago. Read their text, then save yours again.');
        }

        return $this->done('Saved. Every open thread follows it from its next message.');
    }
}
