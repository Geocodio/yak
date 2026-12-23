<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Inertia\ScrollMetadata;

/**
 * The pages of an infinite scroll that a person has on screen, as one answer. A refresh of a grouped list asks for all of
 * them and replaces the rows: a row that moved to another group has no place among rows that were read before.
 */
final class LoadedPages
{
    /** Set by `refreshLoadedPages` on the page. */
    public const string HEADER = 'X-Yak-Loaded-Pages';

    /** shortcut: a person who scrolled further gets no refresh of a grouped list; refresh part of the pages when that matters. */
    public const int MAX = 10;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return LengthAwarePaginator<int, TModel>
     */
    public static function paginate(Builder $query, int $perPage, Request $request): LengthAwarePaginator
    {
        $pages = self::count($request);

        if ($pages === 1) {
            return $query->paginate($perPage);
        }

        $loaded = $query->paginate($perPage * $pages, ['*'], 'page', 1);

        return new LengthAwarePaginator($loaded->items(), $loaded->total(), $perPage, min($pages, max(1, (int) ceil($loaded->total() / $perPage))), ['path' => Paginator::resolveCurrentPath()]);
    }

    /**
     * Where the scroll goes on: after the last page of the answer, and never before its first.
     *
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     */
    public static function metadata(LengthAwarePaginator $paginator, Request $request): ScrollMetadata
    {
        return self::count($request) === 1
            ? ScrollMetadata::fromPaginator($paginator)
            : new ScrollMetadata($paginator->getPageName(), null, $paginator->hasMorePages() ? $paginator->currentPage() + 1 : null, $paginator->currentPage());
    }

    private static function count(Request $request): int
    {
        return max(1, min(self::MAX, (int) $request->header(self::HEADER)));
    }
}
