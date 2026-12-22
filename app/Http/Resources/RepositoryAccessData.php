<?php

namespace App\Http\Resources;

use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Why a person sees the repositories they see: drives the "Connect GitHub" cards and the lines above the lists.
 *
 * @phpstan-type RepositoryAccess array{state: 'not_connected'|'reading'|'unreachable'|'late'|'ready', login: ?string, readAt: ?string, canConnect: bool}
 */
final class RepositoryAccessData
{
    /**
     * - `not_connected`: Yak does not know who this is on GitHub.
     * - `reading`: Yak has not read who can open the repositories yet.
     * - `unreachable`: the same, and GitHub did not answer the last time.
     * - `late`: the list is the last one Yak read, more than an hour ago.
     *
     * `canConnect` is false while an administrator still has to set up the GitHub sign-in.
     *
     * @return RepositoryAccess
     */
    public static function for(User $user): array
    {
        $repositories = Repository::selectable()->withoutVisibilityScope()->toBase();
        $newest = (clone $repositories)->max('people_read_at');
        $readAt = $newest === null ? null : CarbonImmutable::parse($newest);

        return [
            'state' => match (true) {
                ! $user->hasLinkedGitHub() => 'not_connected',
                $readAt === null && ! $repositories->exists() => 'ready',
                $readAt === null, $readAt->lt(now()->subHours(RepositoryPeople::VALID_HOURS)) => Cache::has(RepositoryPeople::FAILED_KEY) ? 'unreachable' : 'reading',
                $readAt->lt(now()->subMinutes(RepositoryPeople::LATE_MINUTES)) => 'late',
                default => 'ready',
            },
            'login' => $user->github_login,
            'readAt' => $readAt?->toIso8601String(),
            'canConnect' => filled(config('services.github.client_id')),
        ];
    }
}
