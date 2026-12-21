<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\Settings\AgentsMd;
use App\Services\Settings\WritingStyles;

/**
 * The AGENTS.md settings page, with the person's writing style. Mirrored by resources/js/types/agentsMd.ts.
 */
final class AgentsMdData
{
    /**
     * @return array{
     *     team: array{text: string, editedBy: ?string, editedAt: ?string},
     *     personal: array{text: string, editedBy: ?string, editedAt: ?string},
     *     canEditTeam: bool,
     *     maxLength: int,
     *     writingStyle: array{style: string, name: string, text: string, editedAt: ?string},
     * }
     */
    public static function for(User $viewer, AgentsMd $files): array
    {
        return [
            'team' => $files->team(),
            'personal' => $files->of($viewer),
            'canEditTeam' => $viewer->isAdmin(),
            'maxLength' => AgentsMd::MAX_LENGTH,
            'writingStyle' => app(WritingStyles::class)->of($viewer),
        ];
    }
}
