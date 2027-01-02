<?php

namespace App\Models;

use App\Services\Repositories\RepositoryPeople;
use Database\Factories\ThreadListViewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A named tab and filter combination of the sidebar thread list. A view is its maker's alone until it is
 * shared; a shared view shows for everyone who can open its repositories, and they can change or delete it.
 * Only its maker can stop sharing it. They can hide a shared view of somebody else for themselves.
 *
 * @property int $id
 * @property ?int $user_id
 * @property string $name
 * @property string $filter
 * @property list<string> $sources
 * @property list<string> $starters
 * @property list<string> $repos
 * @property bool $is_shared
 * @property ?string $grouping
 * @property array<string, mixed>|null $options
 */
class ThreadListView extends Model
{
    /** @use HasFactory<ThreadListViewFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sources' => 'array',
            'starters' => 'array',
            'repos' => 'array',
            'is_shared' => 'boolean',
            'options' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function hiddenBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'thread_list_view_hides')->withTimestamps();
    }

    /**
     * Points every saved view that filters on the old slug at the new one.
     */
    public static function renameRepo(string $oldSlug, string $newSlug): void
    {
        self::query()->whereJsonContains('repos', $oldSlug)->get()->each(function (self $view) use ($oldSlug, $newSlug): void {
            $view->update(['repos' => array_values(array_unique(array_map(fn (string $repo): string => $repo === $oldSlug ? $newSlug : $repo, $view->repos)))]);
        });
    }

    /**
     * A person's own view always shows to them. A shared one shows when they can open every repository it filters on,
     * so it names none that they cannot open on GitHub.
     */
    public function isVisibleTo(User $user): bool
    {
        return $this->user_id === $user->id
            || ($this->is_shared && array_all($this->repos, fn (string $slug): bool => app(RepositoryPeople::class)->canSeeSlug($user, $slug)));
    }

    /**
     * The viewer's own views and every shared one, oldest first, with a flag for shared views the viewer hid.
     *
     * @return list<array{id: int, name: string, filter: string, sources: list<string>, starters: list<string>, repos: list<string>, grouping: ?string, options: array<string, mixed>|null, isShared: bool, isMine: bool, ownerName: string, isHidden: bool}>
     */
    public static function listFor(User $user): array
    {
        $hidden = ThreadListViewHide::query()->where('user_id', $user->id)->pluck('thread_list_view_id')->all();

        return array_values(self::query()
            ->with('user:id,name')
            ->where(fn ($query) => $query->where('user_id', $user->id)->orWhere('is_shared', true))
            ->orderBy('id')
            ->get()
            ->filter(fn (self $view): bool => $view->isVisibleTo($user))
            ->map(fn (self $view): array => [
                'id' => $view->id,
                'name' => $view->name,
                'filter' => $view->filter,
                'sources' => $view->sources,
                'starters' => $view->starters,
                'repos' => $view->repos,
                'grouping' => $view->grouping,
                'options' => $view->options,
                'isShared' => $view->is_shared,
                'isMine' => $view->user_id === $user->id,
                'ownerName' => $view->user->name ?? 'a former teammate',
                'isHidden' => in_array($view->id, $hidden, true),
            ])
            ->all());
    }
}
