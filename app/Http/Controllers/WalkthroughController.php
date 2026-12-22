<?php

namespace App\Http\Controllers;

use App\Http\Resources\WalkthroughPageData;
use App\Models\Artifact;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Repositories\RepositoryPeople;
use App\Support\ServedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class WalkthroughController extends Controller
{
    /**
     * The player page. Only the video and pull request facts reach it; {@see self::resolve()} decides who may open it.
     */
    public function show(string $task): Response
    {
        [$task, $isVisibleToViewer] = $this->resolve($task);

        return Inertia::render('Walkthroughs/Show', WalkthroughPageData::for($task, $isVisibleToViewer));
    }

    /**
     * The newest cut, streamed with range support so seeking works. The session is the credential, under the same
     * rule as the page.
     */
    public function video(string $task): BinaryFileResponse
    {
        [, , $cut] = $this->resolve($task);

        abort_unless(Storage::disk('artifacts')->exists($cut->disk_path), 404);

        return ServedFile::response(Storage::disk('artifacts')->path($cut->disk_path), $cut->filename, inline: true);
    }

    /**
     * A viewer who may see the task gets its walkthrough. For any other signed-in viewer the task from a private
     * thread is served only once it has a pull request, and to people who can open its repository, because the video then shows code the pull request already
     * exposes; without one it answers 404, the same as for a task that does not exist. A task without a cut
     * answers 404 as well.
     *
     * @return array{0: YakTask, 1: bool, 2: Artifact}
     */
    private function resolve(string $publicId): array
    {
        $visibleTask = YakTask::query()->where('public_id', $publicId)->first();
        $task = $visibleTask ?? YakTask::query()->withoutVisibilityScope()->where('public_id', $publicId)->whereNotNull('pr_url')->firstOrFail();
        // The pull request shows the code only to people who can open its repository.
        $people = app(RepositoryPeople::class);
        $viewer = auth()->user() ?? abort(401);
        $thread = $task->thread()->withoutGlobalScopes()->first();
        // As for a team link to a file: the video can show what a sensitive connection answered.
        abort_if($visibleTask === null && $thread !== null && ! app(ConnectionSensitivity::class)->mayOpenFilesOf($thread, $viewer), 404);
        abort_unless($thread === null ? $people->canSeeSlug($viewer, (string) $task->repo) : $people->canSeeThread($viewer, $thread), 404);

        $cut = $task->artifacts()->cut()->latest('id')->firstOrFail();

        return [$task, $visibleTask !== null, $cut];
    }
}
