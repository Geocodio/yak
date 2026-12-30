<?php

namespace App\Jobs\Projects;

use App\Channels\Linear\LinearIssueClient;
use App\Models\Project;
use App\Services\Projects\LinearProjects;
use App\Services\Projects\ProjectLifecycle;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Reads one Linear project and brings the project in Yak in step: its name, and whether it is over.
 */
class SyncLinearProjectJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /**
     * @param  string|null  $number  the short number of the project, which only the events of Linear carry
     */
    public function __construct(public readonly string $linearProjectId, public readonly ?string $number = null)
    {
        $this->onQueue('default');
    }

    /** Whether the event is about a project that Yak has. */
    public static function dispatchForWebhook(Request $request): bool
    {
        $id = (string) $request->input('data.id', '');

        if (! Project::query()->where('linear_project_id', $id)->exists()) {
            return false;
        }

        $number = $request->input('data.identifier');
        self::dispatch($id, is_string($number) && $number !== '' ? Str::limit($number, 32, '') : null);

        return true;
    }

    public function handle(LinearIssueClient $client, ProjectLifecycle $lifecycle): void
    {
        $project = Project::query()->where('linear_project_id', $this->linearProjectId)->first();

        if ($project === null) {
            return;
        }

        try {
            foreach ($client->projectsOrFail([$this->linearProjectId]) as $linear) {
                $lifecycle->followLinear($project, $linear, $this->number);
            }
        } catch (RuntimeException $exception) {
            LinearProjects::recordFailure();
            report($exception);
        }
    }
}
