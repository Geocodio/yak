<?php

namespace App\Models;

use App\Actions\CoverSharedAccount;
use App\Enums\ClaudeAccountColor;
use App\Enums\ClaudeAccountIcon;
use App\Enums\ClaudeAccountKind;
use App\Enums\ClaudeAccountStatus;
use App\Services\ClaudeAccounts\AccountNotifier;
use App\Services\ClaudeAccounts\FallbackAccounts;
use App\Services\ClaudeAccounts\UsageReadings;
use App\Services\Push\AccountProblemPush;
use Carbon\CarbonImmutable;
use Database\Factories\ClaudeAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * A credential a turn runs on: a person's setup token or API key, or a Yak
 * system account (no owner).
 *
 * @property ClaudeAccountKind $kind
 * @property ClaudeAccountStatus $status
 * @property ClaudeAccountIcon $icon
 * @property ClaudeAccountColor $color
 * @property string $secret
 * @property bool $is_default
 * @property bool $is_fallback takes new team work while another account waits for its usage limit
 * @property int $max_concurrent_turns
 * @property int $max_concurrent_deep_reviews
 * @property int|null $owner_user_id
 * @property string|null $default_model
 * @property string|null $default_effort
 * @property string|null $last_error
 * @property CarbonImmutable|null $validated_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $usage_limit_resets_at
 * @property string|null $usage_limit_model
 * @property float|null $usage_utilisation
 * @property string|null $fable_usage_scope
 * @property int|null $covered_by_account_id
 * @property CarbonImmutable|null $covered_until
 */
#[Hidden(['secret'])]
class ClaudeAccount extends Model
{
    /** @use HasFactory<ClaudeAccountFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_default' => false,
        'is_fallback' => false,
        'status' => 'active',
        'icon' => 'briefcase',
        'color' => 'violet',
        'max_concurrent_turns' => 16,
        'max_concurrent_deep_reviews' => 2,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ClaudeAccountKind::class,
            'status' => ClaudeAccountStatus::class,
            'icon' => ClaudeAccountIcon::class,
            'color' => ClaudeAccountColor::class,
            'secret' => 'encrypted',
            'is_default' => 'boolean',
            'is_fallback' => 'boolean',
            'max_concurrent_turns' => 'integer',
            'max_concurrent_deep_reviews' => 'integer',
            'validated_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
            'usage_limit_resets_at' => 'immutable_datetime',
            'covered_until' => 'immutable_datetime',
            'usage_utilisation' => 'float',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * The account that stands in for this one while it waits for its usage limit.
     *
     * @return BelongsTo<ClaudeAccount, $this>
     */
    public function coveredBy(): BelongsTo
    {
        return $this->belongsTo(ClaudeAccount::class, 'covered_by_account_id');
    }

    /**
     * The account that runs the team work routed to this one: its cover until the cover ends, else itself. Threads
     * that run already never use a cover.
     */
    public function standIn(): self
    {
        $cover = $this->covered_until?->isFuture() ? $this->coveredBy : null;

        if ($cover === null || ! $cover->isUsable()) {
            return $this;
        }

        // A fallback at its own limit takes nothing over, so the work waits for whichever resets first.
        return $cover->is_fallback && app(CoverSharedAccount::class)->limitResetsAt($cover) !== null ? $this : $cover;
    }

    public function isSystem(): bool
    {
        return $this->owner_user_id === null;
    }

    /** A shared account and a person's own are open to them; of somebody else's account they see only whose it is. */
    public function isVisibleTo(?User $viewer): bool
    {
        return $this->isSystem() || ($viewer !== null && $this->owner_user_id === $viewer->id);
    }

    public function nameFor(?User $viewer): string
    {
        return $this->isVisibleTo($viewer) ? $this->name : $this->teamName();
    }

    /** What everyone may read: the name of a shared account, and only whose account a person's own is. */
    public function teamName(): string
    {
        return $this->isSystem() ? $this->name : Str::before((string) $this->owner?->name, ' ') . "'s account";
    }

    public function isUsable(): bool
    {
        return $this->status === ClaudeAccountStatus::Active
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /**
     * @return array{type: 'oauth_token'|'api_key', value: string}
     */
    public function credential(): array
    {
        return [
            'type' => $this->kind === ClaudeAccountKind::ApiKey ? 'api_key' : 'oauth_token',
            'value' => $this->secret,
        ];
    }

    public static function globalSystemAccount(): ?self
    {
        return static::query()->whereNull('owner_user_id')->where('is_default', true)->first();
    }

    /**
     * Make this the only default among the owner's accounts (or among system
     * accounts when the owner is null).
     */
    public function markDefaultFor(?User $owner): void
    {
        DB::transaction(function () use ($owner): void {
            static::query()
                ->where('owner_user_id', $owner?->id)
                ->whereKeyNot($this->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);

            $this->forceFill(['owner_user_id' => $owner?->id, 'is_default' => true])->save();
        });
    }

    public function markInvalid(string $error): void
    {
        $isNewEpisode = $this->status !== ClaudeAccountStatus::Invalid;

        $this->forceFill(['status' => ClaudeAccountStatus::Invalid, 'last_error' => $error])->save();

        if ($isNewEpisode) {
            app(AccountProblemPush::class)->send($this, "{$this->name} stopped working. Open Settings to fix it.");

            try {
                app(AccountNotifier::class)->invalid($this);
            } catch (Throwable $exception) {
                Log::channel('yak')->warning('Claude account notice failed', ['account_id' => $this->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    public function markExpired(): void
    {
        $this->forceFill(['status' => ClaudeAccountStatus::Expired])->save();
    }

    /**
     * The longest limit is the weekly one. A reset time comes out of a sandbox, so a later one is never believed.
     */
    public static function latestReset(): CarbonImmutable
    {
        return CarbonImmutable::now()->addDays(8);
    }

    /**
     * Remembers when the limit resets. Without a believable time it keeps the one already known, else it takes the fallback.
     *
     * @param  ?string  $model  the model that hit the limit; Fable has a limit of its own, so it is kept until the limit clears
     */
    public function recordUsageLimit(?CarbonImmutable $resetsAt, ?string $model = null): void
    {
        if ($model !== null && ! str_contains((string) $this->usage_limit_model, 'fable')) {
            $this->usage_limit_model = $model;
        }

        $latest = self::latestReset();
        $known = $this->usage_limit_resets_at;
        $reading = app(UsageReadings::class)->limitResetsAt($this);

        $this->forceFill(['usage_limit_resets_at' => match (true) {
            $resetsAt !== null && $resetsAt->isFuture() && $resetsAt->lte($latest) => $resetsAt,
            // Claude sends the reset time when a limit's state changes, so a later stop can come without one.
            $reading !== null => $reading,
            $known !== null && $known->isFuture() && $known->lte($latest) => $known,
            default => now()->addMinutes((int) config('yak.threads.usage_limit_fallback_minutes')),
        }])->save();

        // A fallback that cannot be applied must not fail the turn that reports the limit; the next check tries again.
        rescue(fn () => app(FallbackAccounts::class)->apply());
    }

    public function markUsed(): void
    {
        $this->forceFill(['last_used_at' => now()])->save();
    }

    /**
     * @param  Builder<ClaudeAccount>  $query
     * @return Builder<ClaudeAccount>
     */
    public function scopeChecked(Builder $query): Builder
    {
        return $query->whereNotNull('validated_at');
    }

    /**
     * The accounts the settings page lists: the checked ones and those still being checked. Pickers use
     * {@see scopeChecked()}, so an account whose key was never proven is never offered.
     *
     * @param  Builder<ClaudeAccount>  $query
     * @return Builder<ClaudeAccount>
     */
    public function scopeListed(Builder $query): Builder
    {
        return $query->where(fn (Builder $inner) => $inner->whereNotNull('validated_at')->orWhere('status', ClaudeAccountStatus::Checking));
    }

    public function expiresSoon(): bool
    {
        return $this->expires_at !== null
            && $this->expires_at->isFuture()
            && $this->expires_at->lte(now()->addDays((int) config('claude-accounts.expiry_warning_days')));
    }
}
