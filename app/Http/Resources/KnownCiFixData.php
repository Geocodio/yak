<?php

namespace App\Http\Resources;

use App\DataTransferObjects\KnownCiFix;
use App\Support\TaskPageUrl;

/**
 * A fix in another thread for a failed check, as a page shows it. `url` is the pull request, or the thread while there is
 * none; null when the viewer may not open that thread. The array shape is the source of truth for `KnownCiFix` in
 * `resources/js/threads/reviewStatus.ts`.
 *
 * @phpstan-type KnownCiFixShape array{state: 'working'|'open'|'merged', number: ?int, url: ?string, isAwaited: bool}
 */
final class KnownCiFixData
{
    /**
     * The fixes by the same keys. The thread links are read once for all of them.
     *
     * @param  array<string, KnownCiFix>  $fixes
     * @return array<string, KnownCiFixShape>
     */
    public static function all(array $fixes): array
    {
        $taskIds = array_values(array_unique(array_map(fn (KnownCiFix $fix): int => $fix->taskId, array_filter($fixes, fn (KnownCiFix $fix): bool => $fix->pullRequestUrl === null))));
        $threadUrls = $taskIds === [] ? [] : TaskPageUrl::forVisibleTaskIds($taskIds);

        return array_map(fn (KnownCiFix $fix): array => [
            'state' => $fix->state,
            'number' => $fix->pullRequestNumber,
            'url' => $fix->pullRequestUrl ?? $threadUrls[$fix->taskId],
            'isAwaited' => $fix->isAwaited,
        ], $fixes);
    }
}
