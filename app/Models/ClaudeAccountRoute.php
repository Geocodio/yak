<?php

namespace App\Models;

use App\Enums\ClaudeAccountWork;
use Database\Factories\ClaudeAccountRouteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which Claude account runs one kind of team work in a repository, or in every repository without a route of its own.
 *
 * @property int $id
 * @property string $repo
 * @property ClaudeAccountWork $work
 * @property int $claude_account_id
 */
class ClaudeAccountRoute extends Model
{
    /** @use HasFactory<ClaudeAccountRouteFactory> */
    use HasFactory;

    public const string ALL_REPOSITORIES = '*';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['work' => ClaudeAccountWork::class];
    }

    /**
     * @return BelongsTo<ClaudeAccount, $this>
     */
    public function claudeAccount(): BelongsTo
    {
        return $this->belongsTo(ClaudeAccount::class);
    }
}
