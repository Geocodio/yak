<?php

namespace App\Services\Threads;

use App\Models\Thread;
use App\Models\User;

/**
 * Where a stored `action` event says it came from. The stored `via` names the calling thread by its internal id and
 * carries no title. Whoever reads the event gets the title and public id only when they can see that thread right
 * now, so a later share of the target thread never shows a private caller; a channel broadcast names no thread.
 */
class ActionVia
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function forViewer(string $type, array $data, ?User $viewer): array
    {
        if ($type === SeparateThreadCard::EVENT) {
            return SeparateThreadCard::forViewer($data, $viewer);
        }

        $via = $this->threadVia($type, $data);

        if ($via === null) {
            return $data;
        }

        $caller = is_int($via['threadId'] ?? null) ? Thread::withoutGlobalScopes()->find($via['threadId']) : null;

        $data['via'] = $caller !== null && app(ThreadAccess::class)->canSee($viewer, $caller)
            ? ['source' => 'thread', 'threadId' => $caller->public_id, 'title' => $caller->title !== '' ? $caller->title : $caller->name]
            : ['source' => 'thread'];

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function forBroadcast(string $type, array $data): array
    {
        if ($this->threadVia($type, $data) !== null) {
            $data['via'] = ['source' => 'thread'];
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function threadVia(string $type, array $data): ?array
    {
        $via = $data['via'] ?? null;

        return $type === 'action' && is_array($via) && ($via['source'] ?? null) === 'thread' ? $via : null;
    }
}
