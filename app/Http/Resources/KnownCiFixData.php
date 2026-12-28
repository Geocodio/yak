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
     * @return KnownCiFixShape
     */
    public static function from(KnownCiFix $fix): array
    {
        return [
            'state' => $fix->state,
            'number' => $fix->pullRequestNumber,
            'url' => $fix->pullRequestUrl ?? TaskPageUrl::forVisibleTaskIds([$fix->taskId])[$fix->taskId],
            'isAwaited' => $fix->isAwaited,
        ];
    }
}
