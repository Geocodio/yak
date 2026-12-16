<?php

namespace App\Http\Controllers\Repositories;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Http\Controllers\Controller;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GitHubCiDetectController extends Controller
{
    /**
     * Detects which CI system a GitHub repository uses, for the create-mode form to pre-select once a repo
     * is picked. The answer comes from a background read: `fetched.state` is `loading` until it lands, so
     * the form asks again a moment later.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $fullName = $request->string('full_name')->toString();

        if (preg_match('#^[A-Za-z0-9-]+/[\w.-]+$#', $fullName) !== 1 || (int) config('yak.channels.github.installation_id') === 0) {
            return response()->json(['ciSystem' => 'none', 'state' => 'ready']);
        }

        $fetched = RemoteRead::read(
            "github-ci-detect:{$fullName}",
            300,
            static fn (): array => ['ciSystem' => app(GitHubAppService::class)->detectCiSystem((int) config('yak.channels.github.installation_id'), $fullName)],
            RemoteAudience::forUser((int) $request->user()?->id),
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
