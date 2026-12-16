<?php

namespace App\Http\Resources\Redesign;

use App\Enums\PublicTextCheckKind;
use App\Models\PublicTextCheck;

/**
 * The card of one text that waits for a person to send it to a public sub-thread. The plan board and the page of the
 * sub-thread show the same card, so both shape it here.
 *
 * @phpstan-type PublicTextCheckRow array{id: string, kind: value-of<PublicTextCheckKind>, text: string, repo: string, reason: ?string, revision: int}
 */
final class PublicTextCheckData
{
    /**
     * @return PublicTextCheckRow
     */
    public static function row(PublicTextCheck $check, string $repo): array
    {
        return ['id' => $check->public_id, 'kind' => $check->kind->value, 'text' => $check->text, 'repo' => $repo, 'reason' => $check->reason, 'revision' => $check->revision];
    }
}
