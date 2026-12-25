<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\Repositories\RepositoryPeople;

/**
 * Why a person sees the repositories they see: drives the "Connect GitHub" cards and the lines above the lists.
 *
 * @phpstan-type RepositoryAccess array{state: 'not_connected'|'reading'|'unreachable'|'late'|'ready', login: ?string, readAt: ?string, canConnect: bool}
 */
final class RepositoryAccessData
{
    /**
     * `canConnect` is false while an administrator still has to set up the GitHub sign-in. The states are those of
     * {@see RepositoryPeople::stateFor()}.
     *
     * @return RepositoryAccess
     */
    public static function for(User $user): array
    {
        $people = app(RepositoryPeople::class);
        $readAt = $people->newestRead();

        return [
            'state' => $people->stateFor($user, $readAt),
            'login' => $user->github_login,
            'readAt' => $readAt?->toIso8601String(),
            'canConnect' => filled(config('services.github.client_id')),
        ];
    }
}
