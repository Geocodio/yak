<?php

use App\Http\Resources\ThreadAppNotesData;
use App\Models\Repository;
use App\Models\Thread;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/Notes/NoteTestHelpers.php';

/**
 * @return list<string>
 */
function threadPagePropKeys(Thread $thread): array
{
    $keys = [];

    test()->get(route('threads.show', $thread))->assertOk()->assertInertia(function (AssertableInertia $page) use (&$keys): void {
        $keys = array_keys($page->toArray()['props']);
    });

    return $keys;
}

function appNotesQueryCount(Thread $thread): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    ThreadAppNotesData::for($thread);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('has no app notes prop and no query when the setting is off', function () {
    config(['yak.threads.app_notes' => false]);
    [$thread, $priya] = notesWorld();
    $this->actingAs($priya);

    expect(threadPagePropKeys($thread))->not->toContain('appNotes')
        ->and(appNotesQueryCount($thread))->toBe(0)
        ->and(ThreadAppNotesData::for($thread))->toBeNull();
});

it('builds the prop in one query, however many notes and sub-threads the thread has', function () {
    [$thread, $priya] = appNotesWorld();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $this->actingAs($priya);

    expect(ThreadAppNotesData::for($thread))->toBe(['policyRewrite' => false, 'repositorySlug' => 'acme/widgets'])
        ->and(appNotesQueryCount($thread))->toBe(1);

    foreach (range(1, 30) as $index) {
        postNote($thread, $priya, appNotePayload(['anchor' => ['text' => "Call {$index}"]]))->assertCreated();
    }
    Thread::factory()->count(3)->create(['parent_thread_id' => $thread->id]);

    expect(appNotesQueryCount($thread))->toBe(1)
        ->and(threadPagePropKeys($thread))->toContain('appNotes');
});

it('says when the repository allows the rewrite', function () {
    [$thread, $priya] = appNotesWorld();
    Repository::factory()->create(['slug' => 'acme/widgets', 'preview_notes_policy_rewrite_enabled' => true]);
    $this->actingAs($priya);

    $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page->where('appNotes', ['policyRewrite' => true, 'repositorySlug' => 'acme/widgets']));
});

it('names no repository when the thread has none', function () {
    [$thread] = appNotesWorld();

    expect(ThreadAppNotesData::for($thread))->toBe(['policyRewrite' => false, 'repositorySlug' => null]);
});
