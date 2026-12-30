<?php

namespace App\Http\Controllers\Tasks;

use App\Enums\TaskMode;
use App\Http\Controllers\Controller;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Repositories\PullRequestImages;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Response;

/**
 * Serves an image from a review task's PR body. Rendering the stored body keeps working after the author edits the PR
 * and replaces its images.
 */
class PullRequestImageController extends Controller
{
    public function __invoke(YakTask $task, string $asset, PullRequestImages $images, bool $isTimeBounded = false): Response
    {
        $context = json_decode((string) $task->context, true) ?: [];
        $body = (string) ($context['body'] ?? '');
        abort_if($task->mode !== TaskMode::Review || ! str_contains($body, $asset), 404);

        $repoFullName = Repository::where('slug', $task->repo)->value('github_full_name');
        abort_if($repoFullName === null, 404);

        try {
            return $images->stream((string) $task->id, $asset, $body, $repoFullName, $isTimeBounded);
        } catch (ConnectionException $exception) {
            // The app's web view cannot wait on GitHub; the web page keeps its own behavior.
            throw_unless($isTimeBounded, $exception);

            abort(503, 'GitHub did not answer in time.');
        }
    }
}
