<?php

namespace App\Services\Projects;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Exceptions\ThreadActionRefused;
use App\Models\Artifact;
use App\Models\Thread;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;

/**
 * Serves the `add_to_project` tool: Claude gives a file of its shared folder to the other threads of the project. The
 * tool runs in the thread driver, never in a web request.
 */
class ProjectToolRouter implements YakToolRouter
{
    public function __construct(private readonly YakToolRouter $inner, private readonly ProjectFiles $files, private readonly ThreadArtifacts $artifacts) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        return $call->tool === 'add_to_project' ? $this->add($thread, $call->input['file'] ?? null) : $this->inner->handle($thread, $call);
    }

    private function add(Thread $thread, mixed $name): YakToolResult
    {
        $project = $thread->currentProject();

        if ($project === null) {
            return new YakToolResult(true, 'This thread is in no project, so there are no other threads to share the file with.');
        }

        if (! is_string($name) || preg_match(ProjectFiles::NAME_PATTERN, $name) !== 1) {
            return new YakToolResult(true, 'Give file as the exact name of one file in your shared folder, not a path.');
        }

        // The file was often written in this turn, so Yak has no copy of it yet.
        rescue(fn () => $this->artifacts->collectShared($thread, [$name], ThreadTurns::activeTurn($thread), waitSeconds: 10));
        $artifact = Artifact::query()->shared()->whereIn('yak_task_id', $thread->tasks()->withoutGlobalScopes()->select('id'))->where('filename', $name)->latest('id')->first();

        if ($artifact === null) {
            return new YakToolResult(true, "There is no {$name} in your shared folder. Save it there first.");
        }

        try {
            $given = $this->files->give($thread, $artifact);
        } catch (ThreadActionRefused $refused) {
            return new YakToolResult(true, $refused->getMessage());
        }

        return new YakToolResult(false, match ($given['outcome']) {
            'added' => "{$name} is a file of the project \"{$project->name}\" now. The other threads get it with their next message. The conversation says so.",
            'updated' => "The project \"{$project->name}\" has your new version of {$given['file']->name}. The other threads get it with their next message.",
            'unchanged' => "The project has this version of {$given['file']->name} already.",
            'kept_both' => "Another thread changed {$name} at the same time. The project keeps both: yours is \"{$given['file']->name}\". Tell the person that there are two versions now.",
        });
    }
}
