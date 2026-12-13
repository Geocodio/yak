<?php

namespace App\Services\Connections;

use App\Enums\ConnectionAccess;
use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use App\Enums\ConnectionKind;
use App\Models\Connection;
use App\Models\LinearOauthConnection;
use Illuminate\Support\Str;

/**
 * The Linear connection row. It uses the sign-in of the Linear app, so it exists as soon as Linear is connected.
 */
class LinearConnectionRow
{
    public const URL = 'https://mcp.linear.app/mcp';

    public function ensure(): void
    {
        if (LinearOauthConnection::active() === null || Connection::query()->where('kind', ConnectionKind::Linear)->exists()) {
            return;
        }

        Connection::query()->create([
            'name' => 'Linear',
            'slug' => Connection::withTrashed()->where('slug', 'linear')->exists() ? 'linear-' . Str::lower(Str::random(4)) : 'linear',
            'description' => 'Issues and projects in Linear.',
            'kind' => ConnectionKind::Linear,
            'url' => self::URL,
            'auth' => ConnectionAuth::Oauth,
            'account_mode' => ConnectionAccountMode::Shared,
            'access' => ConnectionAccess::Everyone,
        ]);
    }
}
