<?php

namespace App\Http\Controllers;

use App\Enums\TemplateCopyStatus;
use App\Http\Resources\ServersData;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\SandboxTemplateCopy;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Try again" on a failed template copy.
 */
class RetryTemplateCopyController extends Controller
{
    public function __invoke(Request $request, string $server, SandboxTemplateCopy $copy): RedirectResponse
    {
        abort_unless($copy->server === $server, 404);
        // The repository scope hides what this person cannot open on GitHub.
        abort_unless($copy->repository_id === null || Repository::query()->whereKey($copy->repository_id)->exists(), 404);
        abort_unless($copy->status === TemplateCopyStatus::Failed, 422);

        /** @var User $user */
        $user = $request->user();

        ActionRuns::startAndDispatch($copy, ServersData::RUN_KIND, $user, function (ActionRun $run) use ($copy): void {
            // Stamped first, so the sync does not queue the copy too.
            if (! $copy->updateIfStatus(TemplateCopyStatus::Failed, ['status' => TemplateCopyStatus::Pending, 'last_attempt_at' => now()])) {
                $run->fail('This copy changed before it started.');

                return;
            }

            CopyTemplateToServerJob::dispatch($copy->id, $run->id);
        });

        return back();
    }
}
