<?php

namespace App\Services\Automations\Steps;

use App\Models\AutomationRun;
use App\Support\UntrustedFence;

/**
 * Turns the items of a code step into the payload text of one agent run ({@see AutomationRun::$payload},
 * capped at 16384 characters when stored). The agent gets it fenced as data.
 */
final class StepPayload
{
    /**
     * @param  list<WorkItem>  $items
     */
    public static function text(array $items): string
    {
        return UntrustedFence::wrap((string) json_encode(
            array_map(fn (WorkItem $item): array => ['key' => $item->key, 'title' => $item->title, 'url' => $item->url, 'facts' => $item->facts], $items),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));
    }
}
