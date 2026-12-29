<?php

use App\Http\Resources\PersonRefData;
use App\Models\Thread;
use App\Models\ThreadParticipant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('gives shared work a colour by position, wraps after five, and reads the positions once', function (): void {
    $thread = Thread::factory()->create(['shared_work_started_at' => now()]);
    $people = User::factory()->count(7)->create();
    foreach ($people->take(6)->values() as $index => $person) {
        ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $person->id, 'position' => $index + 1]);
    }

    DB::enableQueryLog();
    $resolve = PersonRefData::resolver($thread);
    $colours = $people->map(fn (User $person): ?int => $resolve($person)['colour'])->all();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($colours)->toBe([1, 2, 3, 4, 5, 1, null])->and($queries)->toBe(1);
});
