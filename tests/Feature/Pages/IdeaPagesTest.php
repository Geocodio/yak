<?php

use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SavedPage;

/*
 * The Ideas page in the states the server builds, saved for the page tests in tests/Pages/ideas.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
});

it('saves the page without ideas', function (): void {
    SavedPage::matches('ideas/empty', $this->get(route('ideas')));
});

it('saves the page with an idea in every state', function (): void {
    $priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    $idea = fn (string $id, string $title, string $at, array $attributes = [], ?User $owner = null): Thread => Thread::factory()->idea($owner ?? $this->jane)->create(['public_id' => $id, 'title' => $title, 'last_activity_at' => $at, ...$attributes]);
    $rest = fn (string $since, ?string $until): array => ['idea_rested_at' => $since, 'idea_rested_by_user_id' => $this->jane->id, 'idea_rests_until' => $until, 'idea_wakes_at' => $until];

    $idea('dream001', 'Offline maps', '2026-01-26 09:00:00', $rest('2026-01-26 09:30:00', '2026-03-02'));
    $withCover = $idea('dream002', 'Dark invoices', '2026-03-02 09:28:00');
    $cover = Artifact::factory()->shared('idea-cover.png')->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $withCover->id])->id]);
    $cover->forceFill(['public_id' => '01JNB0000000000000000COVER'])->save();
    $working = $idea('dream003', 'Faster search', '2026-03-02 09:00:00');
    TaskRun::factory()->create(['thread_id' => $working->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $working->id])->id, 'turn_state' => TurnState::Running]);
    $idea('dream004', 'Price by seat', '2026-03-01 09:00:00', ['open_questions' => [['id' => 'q1', 'userId' => $this->jane->id, 'runId' => null, 'questions' => [['text' => 'Does an invited person count?', 'options' => ['Yes', 'No']]]]]]);
    $idea('dream005', 'Bulk rename', '2026-02-27 09:00:00', ['visibility' => ThreadVisibility::Team], $priya);
    $idea('dream006', 'Time zones', '2026-02-16 09:00:00', $rest('2026-02-16 09:00:00', '2026-04-01'));
    $idea('dream007', 'Read reports aloud', '2026-02-10 09:00:00', $rest('2026-02-10 09:00:00', null));
    $idea('dream008', 'A desktop widget', '2026-01-10 09:00:00', ['idea_let_go_at' => '2026-02-01 09:00:00']);
    $idea('dream009', 'Stickers in comments', '2026-01-05 09:00:00', ['idea_let_go_at' => '2026-01-20 09:00:00']);

    SavedPage::matches('ideas/every-state', $this->get(route('ideas')), optionalProps: ['letGo' => route('ideas')]);
});

it('saves the thread page of an idea', function (): void {
    $idea = Thread::factory()->idea($this->jane)->create(['public_id' => 'dream010', 'title' => 'Offline maps', 'last_activity_at' => now()]);
    YakTask::factory()->success()->create(['thread_id' => $idea->id, 'repo' => $idea->repo, 'description' => 'What if the map still works without a connection?', 'started_by_user_id' => $this->jane->id, 'pr_url' => null]);

    SavedPage::thread('ideas/thread', $idea);
});

it('saves the thread page of an idea with a page, and leaves its cover out of the files', function (): void {
    Storage::fake('artifacts');
    $idea = Thread::factory()->idea($this->jane)->create(['public_id' => 'dream011', 'title' => 'Dark invoices', 'last_activity_at' => now()]);
    $task = YakTask::factory()->success()->create(['thread_id' => $idea->id, 'repo' => $idea->repo, 'description' => 'What if an invoice follows the theme of the reader?', 'started_by_user_id' => $this->jane->id, 'pr_url' => null]);

    $html = fn (string $title, string $body = ''): string => "<!doctype html><html><head><title>{$title}</title></head><body><h1>{$title}</h1>{$body}</body></html>";
    $parts = '<section data-yak-part="decided"><h2>You decided</h2><ul><li>The invoice follows the theme of the reader (Jane)</li></ul></section>'
        . '<section data-yak-part="open"><h2>Still open</h2><ul><li>What does a printed invoice look like?</li></ul></section>'
        . '<section data-yak-part="looked"><h2>Looked at</h2><ul><li><a href="https://example.com/print">How print styles work</a></li></ul></section>'
        . '<section data-yak-part="tested"><h2>Tested</h2><ul></ul></section>';
    $files = ['first-sketch.html' => [10, ''], 'dark-invoices.html' => [5, $html('One invoice, two themes')], 'where-are-we.html' => [4, $html('Where we are', $parts)], 'idea-cover.png' => [3, 'png'], 'build.md' => [2, "# Dark invoices\n\nNeeds acme/app."]];

    foreach ($files as $name => [$minutesAgo, $content]) {
        $file = Artifact::factory()->shared($name)->create(['yak_task_id' => $task->id, 'kept_from_version' => 1, 'created_at' => now()->subMinutes($minutesAgo)]);
        $file->forceFill(['public_id' => str_pad(strtoupper((string) preg_replace('/[^a-z]/', '', $name)), 26, '0')])->save();
        Storage::disk('artifacts')->put((string) $file->disk_path, $content);

        if ($name === 'dark-invoices.html') {
            $file->versions()->create(['version' => 2, 'size_bytes' => 2048, 'content_hash' => 'a', 'created_at' => now()->subMinutes(4)]);
        }
    }

    SavedPage::thread('ideas/thread-with-page', $idea);
});
