<?php

namespace App\Models;

use App\DataTransferObjects\Look;
use App\Enums\PushTokenKind;
use App\Enums\ThreadVisibility;
use App\Enums\WritingStyle;
use App\Services\Devices\ShortLockWait;
use App\Services\Push\Apns\ApnsConfig;
use App\Services\Push\PushEvent;
use Closure;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use NotificationChannels\WebPush\HasPushSubscriptions;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * @property string|null $avatar_url
 * @property array<string, bool>|null $push_event_preferences
 * @property array<string, mixed>|null $look
 * @property int|null $ask_claude_account_id
 * @property int $dust_after_days
 * @property string $thread_list_grouping
 * @property list<string>|null $thread_list_collapsed
 * @property array<string, array<string, mixed>>|null $list_arrangements
 * @property Carbon|null $changelog_seen_at
 * @property Carbon|null $changelog_popout_dismissed_at
 * @property string|null $github_access_token
 * @property string|null $github_refresh_token
 * @property Carbon|null $github_access_token_expires_at
 * @property Carbon|null $github_refresh_token_expires_at
 * @property string|null $shell_username the Unix user this person's shells run as in a sandbox, chosen once (see SandboxShellUser::nameFor)
 * @property ThreadVisibility $default_thread_visibility where the visibility switch of the new-thread form starts
 * @property string|null $agents_md the standing rules for the threads this person starts
 * @property Carbon|null $agents_md_edited_at
 * @property WritingStyle|null $writing_style how Yak writes its replies in the threads this person starts; null is Claude Code's default
 * @property string|null $writing_style_name the name of this person's own style, kept when they pick a built-in one
 * @property string|null $writing_style_text
 * @property Carbon|null $writing_style_edited_at
 * @property string|null $last_merge_method `merge`, `squash` or `rebase`: the last method this person merged with
 * @property array{repo: string, repositories: list<array{repo: string, role: string}>}|null $last_thread_picks what this person picked in the new-thread form last time, where the next one starts
 * @property string|null $linear_email the address this person said they use in Linear, when it is not the one they sign in with
 * @property list<array{id: string, name: string, view: string, filters: array<string, list<string>>, group: string, order: string}>|null $review_list_views
 */
#[Fillable(['name', 'email', 'password', 'slack_user_id', 'direct_messages_enabled', 'default_thread_visibility', 'github_id', 'github_login', 'github_linked_at', 'avatar_url'])]
#[Hidden(['password', 'remember_token', 'github_access_token', 'github_refresh_token', 'agents_md', 'writing_style_text'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasPushSubscriptions, Notifiable;

    /** @var array<string, mixed> */
    protected $attributes = [
        'direct_messages_enabled' => true,
        'default_thread_visibility' => 'team',
    ];

    /**
     * The address Linear knows this person by.
     */
    public function linearEmail(): string
    {
        return $this->linear_email ?? (string) $this->email;
    }

    public function isInLinearAs(?string $email): bool
    {
        return $email !== null && in_array(mb_strtolower($email), [mb_strtolower($this->linearEmail()), mb_strtolower((string) $this->email)], true);
    }

    protected static function booted(): void
    {
        // A teleport goes with its user, so the thread can no longer say who brought work into it.
        static::deleting(function (User $user): void {
            Thread::query()->withoutGlobalScopes()
                ->whereIn('id', Teleport::query()->where('user_id', $user->id)->select('thread_id'))
                ->toBase()->update(['has_known_history' => false]);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'review_list_views' => 'array',
            'has_seen_task_detail_intro_at' => 'datetime',
            'has_seen_setup_card_at' => 'datetime',
            'has_seen_pr_review_intro_at' => 'datetime',
            'agents_md_edited_at' => 'datetime',
            'writing_style' => WritingStyle::class,
            'writing_style_edited_at' => 'datetime',
            'changelog_seen_at' => 'datetime',
            'changelog_popout_dismissed_at' => 'datetime',
            'direct_messages_enabled' => 'boolean',
            'default_thread_visibility' => ThreadVisibility::class,
            'last_thread_picks' => 'array',
            'is_admin' => 'boolean',
            'github_linked_at' => 'datetime',
            'github_access_token' => 'encrypted',
            'github_refresh_token' => 'encrypted',
            'github_access_token_expires_at' => 'datetime',
            'github_refresh_token_expires_at' => 'datetime',
            'password' => 'hashed',
            'push_event_preferences' => 'array',
            'thread_list_collapsed' => 'array',
            'list_arrangements' => 'array',
            'look' => 'array',
        ];
    }

    /**
     * The person's private conversation with Yak, without what is older than Yak keeps, also when it is not deleted yet.
     *
     * @return HasMany<AskMessage, $this>
     */
    public function askMessages(): HasMany
    {
        return $this->hasMany(AskMessage::class)->chaperone()->whereNull('review_number')->where('created_at', '>', now()->subDays((int) config('yak.ask.keep_days')));
    }

    /**
     * The person's questions about places in reviews. Only they read them, and they stay after the merge.
     *
     * @return HasMany<AskMessage, $this>
     */
    public function reviewQuestions(): HasMany
    {
        return $this->hasMany(AskMessage::class)->chaperone()->whereNotNull('review_number');
    }

    /**
     * The account this person picked for their conversation with Yak; null for the shared one.
     *
     * @return BelongsTo<ClaudeAccount, $this>
     */
    public function askClaudeAccount(): BelongsTo
    {
        return $this->belongsTo(ClaudeAccount::class, 'ask_claude_account_id');
    }

    /**
     * Whether this person manages Yak-wide settings: the stored flag, or a
     * listed id in YAK_SYSTEM_ACCOUNT_ADMIN_IDS.
     */
    public function isAdmin(): bool
    {
        return $this->is_admin || $this->isAdminByConfig();
    }

    public function isAdminByConfig(): bool
    {
        return in_array($this->id, config('claude-accounts.admin_user_ids'), true);
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    #[Scope]
    protected function admins(Builder $query): Builder
    {
        return $query->where(fn (Builder $admins) => $admins
            ->where('is_admin', true)
            ->orWhereIn($query->getModel()->getQualifiedKeyName(), config('claude-accounts.admin_user_ids')));
    }

    public function hasLinkedGitHub(): bool
    {
        return $this->github_id !== null;
    }

    /**
     * The picture from the person's Google sign-in, or else the one of their linked GitHub account.
     */
    public function profilePhotoUrl(): ?string
    {
        if (filled($this->avatar_url)) {
            return $this->avatar_url;
        }

        return filled($this->github_login) ? 'https://github.com/' . rawurlencode($this->github_login) . '.png?size=96' : null;
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        return self::initialsOf($this->name);
    }

    /** The first letters of the first and the last word of a name; `?` without a name. */
    public static function initialsOf(?string $name): string
    {
        $words = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return '?';
        }

        return Str::upper(mb_substr($words[0], 0, 1) . (count($words) > 1 ? mb_substr(end($words), 0, 1) : ''));
    }

    /**
     * The user whose email matches, ignoring case and surrounding spaces. Every
     * miss is logged, because no match means that person gets no direct
     * messages.
     */
    public static function findByEmail(?string $email): ?self
    {
        $normalizedEmail = mb_strtolower(trim((string) $email));

        $user = $normalizedEmail === ''
            ? null
            : self::query()->whereRaw('lower(email) = ?', [$normalizedEmail])->first();

        if ($user === null) {
            Log::channel('yak')->info('No Yak user matches email', ['email' => $email]);
        }

        return $user;
    }

    /**
     * @return HasMany<UserEmailAddress, $this>
     */
    public function emailAddresses(): HasMany
    {
        return $this->hasMany(UserEmailAddress::class);
    }

    /**
     * The user who may send email to Yak from this address: the owner of the
     * sign-in address, or of a confirmed extra address. Case and surrounding
     * spaces are ignored. Unconfirmed extra addresses never match.
     */
    public static function findBySenderEmail(?string $email): ?self
    {
        $normalizedEmail = UserEmailAddress::normalize($email);

        if ($normalizedEmail === '') {
            return null;
        }

        return self::query()->whereRaw('lower(email) = ?', [$normalizedEmail])->first()
            ?? self::query()
                ->whereHas('emailAddresses', fn ($query) => $query->where('email', $normalizedEmail)->whereNotNull('confirmed_at'))
                ->first();
    }

    /**
     * @return HasMany<Device, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * Enabled push devices only; the Web Push channel sends to each of them.
     *
     * @return Collection<int, PushDevice>
     */
    public function routeNotificationForWebPush(): Collection
    {
        /** @var Collection<int, PushDevice> */
        return $this->pushSubscriptions()->where('is_enabled', true)->get();
    }

    /**
     * Whether the person has a Mac that is not revoked.
     */
    public function hasMacDevice(): bool
    {
        return $this->devices()->liveMacs()->exists();
    }

    /**
     * The alert tokens of this person's phones that are not revoked. Empty while APNs is not configured, so a person with only a phone is skipped exactly as before APNs existed.
     *
     * @return Collection<int, DevicePushToken>
     */
    public function routeNotificationForApns(): Collection
    {
        if (! app(ApnsConfig::class)->isConfigured()) {
            return new Collection;
        }

        return DevicePushToken::query()
            ->deliverable()
            ->where('kind', PushTokenKind::Alert->value)
            ->whereHas('device', fn (Builder $device) => $device->where('user_id', $this->id))
            ->get();
    }

    /**
     * Whether this person wants pushes for the event. A missing key means on.
     */
    public function wantsPush(PushEvent $event): bool
    {
        return (bool) ($this->push_event_preferences[$event->value] ?? true);
    }

    /**
     * Merges the known switches into the stored value under a row lock, so two quick changes from two phones (or a phone and the web) both stick.
     *
     * @param  array<string, bool>  $preferences
     */
    public function setPushPreferences(array $preferences): void
    {
        $known = array_flip(array_map(fn (PushEvent $event): string => $event->value, PushEvent::cases()));

        $merged = ShortLockWait::transaction(function () use ($preferences, $known): array {
            $locked = self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $merged = array_map('boolval', array_merge($locked->push_event_preferences ?? [], array_intersect_key($preferences, $known)));
            $locked->forceFill(['push_event_preferences' => $merged])->save();

            return $merged;
        }, fn (): Throwable => new HttpException(503, 'Yak is still saving another change to your notifications. Try again in a moment.'));

        $this->forceFill(['push_event_preferences' => $merged])->syncOriginalAttribute('push_event_preferences');
    }

    public function currentLook(): Look
    {
        return Look::read($this->look);
    }

    /**
     * Replaces only the given parts of the stored look, so parts that this release does not know survive.
     *
     * @param  array<string, string>  $changes
     * @return array{previous: Look, look: Look}
     */
    public function changeLook(array $changes): array
    {
        return $this->writeLook(fn (array $stored): array => [...$stored, 'version' => Look::VERSION, ...$changes]);
    }

    /**
     * Removes the parts this release knows and keeps the rest.
     *
     * @return array{previous: Look, look: Look}
     */
    public function resetLook(): array
    {
        return $this->writeLook(fn (array $stored): ?array => array_diff_key($stored, array_flip(Look::KEYS)) ?: null);
    }

    /**
     * Under a row lock, so two quick changes from two devices both stick.
     *
     * @param  Closure(array<mixed>): (array<mixed>|null)  $change
     * @return array{previous: Look, look: Look}
     */
    private function writeLook(Closure $change): array
    {
        [$previous, $stored] = ShortLockWait::transaction(function () use ($change): array {
            $locked = self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            if (Look::isNewer($locked->look)) {
                throw new HttpException(409, 'A newer version of Yak saved your look. Reload the page and try again.');
            }

            $previous = $locked->currentLook();
            $stored = $change($locked->look ?? []);
            $locked->forceFill(['look' => $stored])->save();

            return [$previous, $stored];
        }, fn (): Throwable => new HttpException(503, 'Yak is still saving another change to your look. Try again in a moment.'));

        $this->forceFill(['look' => $stored])->syncOriginalAttribute('look');

        return ['previous' => $previous, 'look' => Look::read($stored)];
    }

    /**
     * @return HasMany<SshKey, $this>
     */
    public function sshKeys(): HasMany
    {
        return $this->hasMany(SshKey::class);
    }

    /**
     * @return HasOne<GithubKeySync, $this>
     */
    public function githubKeySync(): HasOne
    {
        return $this->hasOne(GithubKeySync::class);
    }
}
