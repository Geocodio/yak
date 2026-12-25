<?php

namespace App\Http\Controllers\Repositories;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Http\Controllers\Controller;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\InstallationRepositories;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GitHubCiDetectController extends Controller
{
    /**
     * Detects which CI system a GitHub repository uses, for the create-mode form to pre-select once a repo
     * is picked. The answer comes from a background read: `fetched.state` is `loading` until it lands, so
     * the form asks again a moment later. A repository that is not this person's to add answers `none`, like one without CI.
     */
    public function __invoke(Request $request, InstallationRepositories $installation): JsonResponse
    {
        $user = $request->user() ?? abort(401);
        $fullName = $request->string('full_name')->toString();

        $offered = preg_match('#^[A-Za-z0-9-]+/[\w.-]+$#', $fullName) === 1 ? $installation->offeredTo($user, $fullName) : null;

        if ($offered === null) {
            return response()->json(['ciSystem' => 'none', 'state' => 'ready']);
        }

        // The repository is not on Yak yet, so only the offer knows which installation reaches it.
        $installationId = $offered['installation_id'] ?? (int) config('yak.channels.github.installation_id');
        $fetched = RemoteRead::read(
            "github-ci-detect:{$fullName}",
            300,
            static fn (): array => ['ciSystem' => app(GitHubAppService::class)->detectCiSystem($installationId, $fullName)],
            RemoteAudience::forUser($user),
        );

        return response()->json([
            'ciSystem' => $fetched['data']['ciSystem'] ?? 'none',
            'state' => $fetched['state'] === 'loading' ? 'loading' : 'ready',
        ]);
    }

    /**
     * Reads the CI system straight from GitHub. It makes the call itself, so it belongs in a queued job.
     */
    public function detectCiSystem(string $fullName): string
    {
        return app(GitHubAppService::class)->detectCiSystem((int) config('yak.channels.github.installation_id'), $fullName);
    }
}
