<?php

namespace App\Prompts;

use App\DataTransferObjects\PreviewManifest;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Threads\Preview\ThreadPreviewDevServer;

/**
 * What the agent is told about send_api_request. The text is added to the system prompt in code, and only when the
 * manifest has an `api` block, so a repository without an API app sees no change. Before a preview of the thread has
 * read its manifest, the stored settings of the repository stand in, so the first turn already gets the rules.
 */
final class ApiRequestRules
{
    public static function text(Thread $thread): ?string
    {
        if ($thread->hasPublicRepoLimits()) {
            return null;
        }

        $manifest = app(ThreadPreviewDevServer::class)->cachedManifest($thread) ?? self::storedManifest($thread);

        if ($manifest === null || array_filter($manifest->apps, fn ($app): bool => $app->api !== null) === []) {
            return null;
        }

        return implode("\n", [
            'API REQUESTS:',
            '- Before your first edit of an API change, send the requests that cover it with send_api_request, for example "Lists orders" for GET /v1/orders with expected_status 200.',
            '- After your last edit of a turn that changed the API, restart the app if it does not reload. Then send the same names again, together with the requests that prove the change: the new behavior, the unchanged case and one refusal, such as "Rejects a bad order id" with expected_status 422.',
            '- Name each request by the behavior it shows, not by its path. The same name sends again and adds a response to the same request.',
            '- Use keep: false to explore. Only requests that are evidence stay in the list, at most 5 per turn.',
            '- Never put response bodies or headers in a pull request description, a commit message or a comment: they can hold keys and personal data. Say what the status and the behavior were.',
        ]);
    }

    private static function storedManifest(Thread $thread): ?PreviewManifest
    {
        $stored = $thread->repo === null ? null : Repository::query()->where('slug', $thread->repo)->first()?->storedSettings()->previewManifest();

        return is_array($stored) ? PreviewManifest::fromArray($stored) : null;
    }
}
