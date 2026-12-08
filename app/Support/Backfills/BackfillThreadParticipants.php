<?php

namespace App\Support\Backfills;

use Illuminate\Support\Facades\DB;

/**
 * Seeds thread participants from the people who drove earlier runs, in the
 * order each first drove one. The position of a person comes from that order
 * alone, so running it again gives the same rows. A thread that already has two
 * or more people is stamped as shared now, so its earlier work stays unmarked.
 * It runs in one transaction.
 */
class BackfillThreadParticipants
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $now = now();

            $drivers = DB::table('task_runs')
                ->whereNotNull('thread_id')
                ->whereNotNull('driver_user_id')
                ->select('thread_id', 'driver_user_id', DB::raw('MIN(started_at) as first_started_at'))
                ->groupBy('thread_id', 'driver_user_id')
                ->orderBy('thread_id')
                ->orderBy('first_started_at')
                ->orderBy('driver_user_id')
                ->get();

            $counts = [];

            foreach ($drivers as $driver) {
                $position = ($counts[$driver->thread_id] ?? 0) + 1;
                $counts[$driver->thread_id] = $position;

                DB::table('thread_participants')->insertOrIgnore([
                    'thread_id' => $driver->thread_id,
                    'user_id' => $driver->driver_user_id,
                    'position' => $position,
                    'first_acted_at' => $driver->first_started_at,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $sharedThreadIds = array_keys(array_filter($counts, fn (int $count): bool => $count >= 2));

            foreach (array_chunk($sharedThreadIds, 500) as $chunk) {
                DB::table('threads')->whereIn('id', $chunk)->whereNull('shared_work_started_at')->update(['shared_work_started_at' => $now]);
            }
        });
    }
}
