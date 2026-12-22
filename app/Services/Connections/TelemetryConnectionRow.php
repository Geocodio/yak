<?php

namespace App\Services\Connections;

use App\Enums\ConnectionAccess;
use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use App\Enums\ConnectionKind;
use App\Models\Connection;
use Illuminate\Support\Str;

/**
 * The row for the traces, logs and metrics of this Yak. It has no address of its own: it exists while the server is set
 * up to read its telemetry. It starts off and sensitive, because a trace can hold the address of a private thread.
 */
class TelemetryConnectionRow
{
    public function ensure(): void
    {
        $row = Connection::withTrashed()->where('kind', ConnectionKind::Telemetry)->whereNull('url')->first();

        // Removing keeps the row, so what an admin chose is there again when the server is set up again.
        if (! config('yak.connections.own_telemetry')) {
            if ($row !== null && ! $row->trashed()) {
                $row->delete();
            }

            return;
        }

        if ($row !== null) {
            if ($row->trashed()) {
                $row->restore();
            }

            return;
        }

        Connection::query()->create([
            'name' => 'Yak telemetry',
            'slug' => Connection::withTrashed()->where('slug', 'yak-telemetry')->exists() ? 'yak-telemetry-' . Str::lower(Str::random(4)) : 'yak-telemetry',
            'description' => 'Traces, logs and metrics of this Yak.',
            'kind' => ConnectionKind::Telemetry,
            'auth' => ConnectionAuth::None,
            'account_mode' => ConnectionAccountMode::Shared,
            'access' => ConnectionAccess::Everyone,
            'is_sensitive' => true,
            'is_active' => false,
        ]);
    }
}
