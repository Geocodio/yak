<?php

namespace App\Http\Controllers;

use App\DataTransferObjects\ChangelogEntry;
use App\Http\Resources\ChangelogDayData;
use App\Models\User;
use App\Support\Changelog\Changelog;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ChangelogController extends Controller
{
    private const DAYS_PER_PAGE = 60;

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $requested = $request->query('before');
        $before = is_string($requested) && CarbonImmutable::hasFormat($requested, 'Y-m-d') ? $requested : null;
        $days = Changelog::entries()
            ->when($before !== null, fn ($entries) => $entries->filter(fn (ChangelogEntry $entry): bool => $entry->releasedAt->toDateString() < $before))
            ->groupBy(fn (ChangelogEntry $entry): string => $entry->releasedAt->toDateString());
        $shown = $days->take(self::DAYS_PER_PAGE);
        $lastSeenAt = $user->changelog_seen_at;

        $props = [
            'days' => $shown->map(fn ($entries, string $date): array => ChangelogDayData::from(CarbonImmutable::parse($date), $entries))->values()->all(),
            'lastSeenAt' => $lastSeenAt?->toIso8601String(),
            'earlierUrl' => $days->count() > self::DAYS_PER_PAGE ? route('changelog', ['before' => $shown->keys()->last()]) : null,
        ];

        // A reload that Inertia answers with a 409 is not a visit: the browser repeats it on the new version.
        $isStaleInertiaVisit = $request->header('X-Inertia') !== null && $request->header('X-Inertia-Version', Inertia::getVersion()) !== Inertia::getVersion();

        if (! $isStaleInertiaVisit) {
            $user->forceFill(['changelog_seen_at' => Changelog::latestReleasedAt() ?? now()])->save();
        }

        return Inertia::render('Changelog/Index', $props);
    }

    public function dismiss(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $newest = Changelog::unseenFeatures(Changelog::baselineFor($user))->first();

        if ($newest !== null) {
            $user->forceFill(['changelog_popout_dismissed_at' => $newest->releasedAt])->save();
        }

        return back();
    }

    public function latest(): JsonResponse
    {
        $entry = Changelog::latestFeature();

        return response()->json($entry === null ? [] : ['title' => $entry->title, 'url' => route('changelog')]);
    }
}
