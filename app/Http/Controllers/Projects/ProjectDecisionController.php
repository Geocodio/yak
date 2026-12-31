<?php

namespace App\Http\Controllers\Projects;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\Thread;
use App\Services\Projects\ProjectLifecycle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The decisions of a project. A person's press makes one and takes one out: Claude has no tool for it.
 */
class ProjectDecisionController extends Controller
{
    use AnswersProjectActions;

    /** shortcut: every decision goes along with the first message of a thread, so the list stays short; summarise them once a team needs more. */
    private const int MAX_DECISIONS = 100;

    public function store(Request $request, Project $project): RedirectResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:2000'],
            'thread' => ['nullable', 'string', 'size:8'],
            'source' => ['nullable', 'required_with:thread', 'string', 'max:100'],
        ], ['text.required' => 'Write the decision.', 'text.max' => 'A decision has 2,000 characters at most.']);
        $user = $this->person($request);
        $thread = isset($validated['thread']) ? Thread::query()->visibleTo($user)->where('public_id', $validated['thread'])->firstOrFail()->rootThread() : null;

        if ($thread !== null && $thread->project_id !== $project->id) {
            throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, "This thread is not in \"{$project->name}\" any more.");
        }

        $decision = DB::transaction(function () use ($project, $thread, $user, $validated): ProjectDecision {
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);
            $kept = $thread === null ? null : $locked->decisions()->where('thread_id', $thread->id)->where('source_key', $validated['source'])->first();

            if ($kept === null && $locked->decisions()->count() >= self::MAX_DECISIONS) {
                throw ThreadActionRefused::because('project_full', 'A project holds up to ' . self::MAX_DECISIONS . ' decisions. Remove one first.');
            }

            return $kept ?? ProjectDecision::query()->create([
                'project_id' => $locked->id,
                'thread_id' => $thread?->id,
                'user_id' => $user->id,
                'text' => $validated['text'],
                'source_key' => $thread === null ? null : $validated['source'],
            ]);
        });
        ProjectLifecycle::tellThreads($project);

        return $this->done('Kept as a decision. Every open thread follows it from its next message.', route('projects.decisions.undo', [$project, $decision]));
    }

    public function destroy(Project $project, ProjectDecision $decision): RedirectResponse
    {
        $this->setRemoved($project, $decision, true);

        return $this->done('The decision is removed.', route('projects.decisions.restore', [$project, $decision]));
    }

    /** Undo of a decision that was just kept: it goes without a second Undo. */
    public function undo(Project $project, ProjectDecision $decision): RedirectResponse
    {
        $this->setRemoved($project, $decision, true);

        return $this->done('The decision is removed.');
    }

    public function restore(Project $project, ProjectDecision $decision): RedirectResponse
    {
        $this->setRemoved($project, $decision, false);

        return $this->done('The decision is back.');
    }

    private function setRemoved(Project $project, ProjectDecision $decision, bool $isRemoved): void
    {
        abort_unless($decision->project_id === $project->id, 404);
        $decision->update(['removed_at' => $isRemoved ? now() : null]);
        ProjectLifecycle::tellThreads($project);
    }
}
