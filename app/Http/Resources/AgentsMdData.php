<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\Settings\AgentsMd;

/**
 * The AGENTS.md settings page. Mirrored by resources/js/types/agentsMd.ts.
 */
final class AgentsMdData
{
    /**
     * @return array{
     *     team: array{text: string, editedBy: ?string, editedAt: ?string},
     *     personal: array{text: string, editedBy: ?string, editedAt: ?string},
     *     canEditTeam: bool,
     *     maxLength: int,
     * }
     */
    public static function for(User $viewer, AgentsMd $files): array
    {
        return [
            'team' => $files->team(),
            'personal' => $files->of($viewer),
            'canEditTeam' => $viewer->isAdmin(),
            'maxLength' => AgentsMd::MAX_LENGTH,
        ];
    }
}
