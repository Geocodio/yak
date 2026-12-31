<?php

use App\Enums\TaskRunKind;
use App\Models\AskMessage;
use App\Models\AskPicture;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Tests\Support\SavedPage;

/*
 * Pages of Ask Yak, for the page tests in tests/Pages/ask. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    Repository::factory()->create(['slug' => 'acme/app', 'name' => 'app', 'is_default' => true]);
    Repository::factory()->create(['slug' => 'acme/billing', 'name' => 'billing']);
    ClaudeAccount::factory()->system()->default()->create(['name' => 'Shared', 'validated_at' => now()]);
    $this->mine = ClaudeAccount::factory()->create(['name' => 'Jane', 'owner_user_id' => $this->jane->id, 'validated_at' => now()]);
    $this->actingAs($this->jane);
});

/** Yesterday's thread about the export, and three questions. */
function askedBefore(User $person): Thread
{
    $thread = Thread::factory()->create(['public_id' => 'expnrt01', 'created_by_user_id' => $person->id, 'title' => 'Speed up the export', 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Speed up the export', 'repo' => 'acme/app']);
    $asked = fn (string $question, string $answer, int $hoursAgo, array $more = []) => AskMessage::factory()->answered($answer)->create([
        'user_id' => $person->id, 'question' => $question, 'answer_ms' => 1400, 'seen_at' => now(), 'created_at' => now()->subHours($hoursAgo), ...$more,
    ]);
    $export = $asked('Why is the nightly export slow? The times are in [Image #1] and [File #2]', "The export reads every row twice.\n\nIt loads the full list to count it, and then loads it again to write the file. A cursor does both in one pass.", 20, ['thread_id' => $thread->id]);
    TaskAttachment::factory()->ofQuestion($export)->create(['original_name' => 'export-times.png', 'reference' => 'Image #1', 'size_bytes' => 48_000]);
    TaskAttachment::factory()->ofQuestion($export)->file('export.log')->create(['reference' => 'File #2', 'size_bytes' => 9_400]);
    $asked('How long do we keep the logs?', "**30 days.** The value is `retention_days` in `config/logging.php`.\n\n- Errors stay 90 days.\n- Audit lines never expire.", 2);
    $invoices = $asked('When do we send the invoices?', 'Placeholder', 1);
    $picture = fn (string $title, bool $isDrawing, int $width, int $height) => AskPicture::factory()->create(['ask_message_id' => $invoices->id, 'title' => $title, 'is_drawing' => $isDrawing, 'width' => $width, 'height' => $height])->id;
    $invoices->update(['answer' => "Invoices go out at 6 in the morning, New York time.\n\nThe job runs once a day. If it fails, it tries again after an hour, up to three times.\n\n![How invoices go out](/ask/pictures/{$picture('How invoices go out', true, 640, 250)})\n\n![The invoices page](/ask/pictures/{$picture('The invoices page', false, 1440, 900)})"]);
    $picture('A picture that Claude left out', false, 40, 20);
    $asked('Which review took the longest this week?', 'The one of the export, with 41 minutes. Most of that time went to one agent that read the whole history of the file, and the rest of the review waited for it to end.', 1);

    return $thread;
}

it('saves home with a conversation', function (): void {
    askedBefore($this->jane);

    SavedPage::matches('ask/home', $this->get('/'), [route('ask.index')]);
});

it('saves home before the first question', function (): void {
    SavedPage::matches('ask/first-time', $this->get('/'), [route('ask.index')]);
});

it('saves a thread with a conversation behind it', function (): void {
    SavedPage::thread('ask/thread', askedBefore($this->jane), [route('ask.index')]);
});

it('saves the account of the conversation', function (): void {
    SavedPage::matches('ask/claude-accounts', $this->get(route('settings.claude-accounts')), [route('ask.index')]);
});

it('saves the usage of an account with questions', function (): void {
    foreach ([[$this->jane, 2], [$this->jane, 26], [User::factory()->create(), 3]] as [$person, $hoursAgo]) {
        TaskRun::factory()->create(['yak_task_id' => null, 'thread_id' => null, 'kind' => TaskRunKind::Ask, 'claude_account_id' => $this->mine->id, 'driver_user_id' => $person->id, 'cost_usd' => 0, 'recorded_cost_usd' => 0.4, 'started_at' => now()->subHours($hoursAgo)]);
    }

    SavedPage::matches('ask/usage', $this->get(route('usage')), [route('ask.index')], optionalProps: ['usageDetail' => route('usage', ['detail' => ['account' => $this->mine->id, 'group' => 'ask', 'days' => 14, 'limit' => 6]])]);
});
