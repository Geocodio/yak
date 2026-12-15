<?php

namespace App\Models;

use Database\Factories\ThreadListViewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A named tab and filter combination of the sidebar thread list. A view is its maker's alone until it is
 * shared; a shared view shows for everyone, and anyone can change or delete it. Only its maker can stop
 * sharing it. Anyone can hide a shared view of somebody else for themselves.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $filter
 * @property list<string> $sources
 * @property list<string> $starters
 * @property list<string> $repos
 * @property bool $is_shared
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

    public function isVisibleTo(User $user): bool
    {
        return $this->is_shared || $this->user_id === $user->id;
    }

    /**
     * The viewer's own views and every shared one, oldest first, with a flag for shared views the viewer hid.
     *
     * @return list<array{id: int, name: string, filter: string, sources: list<string>, starters: list<string>, repos: list<string>, isShared: bool, isMine: bool, ownerName: string, isHidden: bool}>
     */
    public static function listFor(User $user): array
    {
        $hidden = ThreadListViewHide::query()->where('user_id', $user->id)->pluck('thread_list_view_id')->all();

        return array_values(self::query()
            ->with('user:id,name')
            ->where(fn ($query) => $query->where('user_id', $user->id)->orWhere('is_shared', true))
            ->orderBy('id')
            ->get()
            ->map(fn (self $view): array => [
                'id' => $view->id,
                'name' => $view->name,
                'filter' => $view->filter,
                'sources' => $view->sources,
                'starters' => $view->starters,
                'repos' => $view->repos,
                'isShared' => $view->is_shared,
                'isMine' => $view->user_id === $user->id,
                'ownerName' => (string) $view->user?->name,
                'isHidden' => in_array($view->id, $hidden, true),
            ])
            ->all());
    }
}
