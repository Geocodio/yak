<?php

namespace Database\Seeders\Redesign;

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * An idea in every state the Ideas page can show, most of them of the person that `/letmein` signs in as.
 */
trait SeedsDemoIdeas
{
    private const string IDEAS_MARKER = 'Offline maps';

    private function demoIdeas(): void
    {
        // Added later, so a database that already holds the story gets them too.
        if (Thread::query()->withoutGlobalScopes()->where('title', self::IDEAS_MARKER)->exists()) {
            return;
        }

        $this->loadDemoPeople();
        $viewer = $this->demoViewer();
        // The story starts an hour ago, which may be yesterday.
        $today = $this->start->addMinutes(self::HISTORY_MINUTES)->startOfDay();

        DB::transaction(function () use ($today, $viewer): void {
            $this->idea(self::IDEAS_MARKER, 'What if the map still works without a connection?', $viewer, ['last_activity_at' => $today->subWeeks(5), 'idea_rested_at' => $today->subWeeks(5), 'idea_rested_by_user_id' => $viewer->id, 'idea_rests_until' => $today->toDateString(), 'idea_wakes_at' => $today]);

            [, $invoices] = $this->idea('Dark invoices', 'What if an invoice follows the theme of the reader?', $viewer, ['last_activity_at' => $this->start->addMinutes(self::HISTORY_MINUTES - 2)]);

            $this->darkInvoicesPages($invoices);

            [$search, $task] = $this->idea('Faster search', 'What if search answers while people type?', $viewer, ['last_activity_at' => $this->start->addMinutes(50), 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'demo-idea'], hasCover: false, isAnswered: false);
            $this->prompt($search, $this->run_($search, $task, 50, null, TurnState::Running), (string) $task->description, $viewer);

            $this->idea('Price by seat', 'What if teams pay for the seats they use?', $viewer, ['last_activity_at' => $this->start->subDay(), 'open_questions' => [['id' => (string) Str::uuid(), 'userId' => $viewer->id, 'runId' => null, 'questions' => [['text' => 'Does an invited person who never signed in count as a seat?', 'options' => ['Yes', 'No']]]]]], hasCover: false);
            $this->idea('Bulk rename', 'What if customers could rename many files at once?', $this->priya, ['visibility' => ThreadVisibility::Team, 'last_activity_at' => $this->start->subDays(3)]);

            $this->idea('Time zones', 'What if every report shows the time of the reader?', $viewer, ['last_activity_at' => $today->subWeeks(2), 'idea_rested_at' => $today->subWeeks(2), 'idea_rested_by_user_id' => $viewer->id, 'idea_rests_until' => $today->addWeeks(6)->toDateString(), 'idea_wakes_at' => $today->addWeeks(6)]);
            $this->idea('Read reports aloud', 'What if a report can read itself to me?', $viewer, ['last_activity_at' => $today->subWeeks(3), 'idea_rested_at' => $today->subWeeks(3), 'idea_rested_by_user_id' => $viewer->id], hasCover: false);

            $this->idea('A desktop widget', 'What if the numbers of today are on the desktop?', $viewer, ['last_activity_at' => $today->subMonths(2), 'idea_let_go_at' => $today->subMonth()], hasCover: false);
            $this->idea('Stickers in comments', 'What if people can answer with a sticker?', $viewer, ['last_activity_at' => $today->subMonths(3), 'idea_let_go_at' => $today->subMonths(2)], hasCover: false);
        });
    }

    /**
     * A page to try in place of the simple one, and the summary that the agent keeps from the first decision on.
     */
    private function darkInvoicesPages(YakTask $task): void
    {
        $page = Artifact::query()->shared()->where('yak_task_id', $task->id)->where('filename', 'dark-invoices.html')->firstOrFail();
        $html = (string) file_get_contents(__DIR__ . '/pages/dark-invoices.html');
        Storage::disk('artifacts')->put((string) $page->disk_path, $html);
        $page->forceFill(['size_bytes' => Storage::disk('artifacts')->size((string) $page->disk_path)])->save();
        // Two earlier versions, so the page has something to compare.
        $page->forceFill(['kept_from_version' => 1])->save();
        Storage::disk('artifacts')->put($page->versionPath(1), '<!doctype html><html><head><title>First sketch</title></head><body style="font-family:sans-serif;margin:3rem"><h1>Invoice 1042</h1><p>Acme, 3 seats, $90</p></body></html>');

        foreach ([2, 3] as $version) {
            $page->versions()->create(['version' => $version, 'size_bytes' => strlen($html), 'content_hash' => md5((string) $version), 'created_at' => now()]);
            Storage::disk('artifacts')->put($page->versionPath($version), $version === 2 ? str_replace('One invoice, two themes', 'One invoice, one theme', $html) : $html);
        }

        $list = fn (string ...$points): string => '<ul><li>' . implode('</li><li>', $points) . '</li></ul>';
        $this->sharedPage($task, 'where-are-we.html', 'Where we are', '<section data-yak-part="decided"><h2>You decided</h2>' . $list('The invoice follows the theme of the reader (Jane)', 'The logo keeps its own colours (Jane)') . '</section>'
            . '<section data-yak-part="open"><h2>Still open</h2>' . $list('What does a printed invoice look like?', 'Does the PDF follow the theme too?') . '</section>'
            . '<section data-yak-part="looked"><h2>Looked at</h2>' . $list('<a href="https://developer.mozilla.org/docs/Web/CSS/@media/prefers-color-scheme">How a page knows the theme</a>') . '</section>'
            . '<section data-yak-part="tested"><h2>Tested</h2>' . $list('12 made-up invoices in both themes: every amount is readable') . '</section>');
        $path = "{$task->id}/shared/build.md";
        $text = "# Dark invoices\n\n## Goal\n\nAn invoice follows the theme of the reader.\n\n## Decided\n\n- The invoice follows the theme of the reader (Jane)\n- The logo keeps its own colours (Jane)\n\n## Still open\n\n- What does a printed invoice look like?\n\n## Repositories\n\n- acme/app\n\n## Check\n\nOpen an invoice in both themes.\n";
        Storage::disk('artifacts')->put($path, $text);
        Artifact::factory()->shared('build.md')->create(['yak_task_id' => $task->id, 'disk_path' => $path, 'size_bytes' => strlen($text), 'created_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: Thread, 1: YakTask}
     */
    private function idea(string $title, string $description, User $owner, array $attributes, bool $hasCover = true, bool $isAnswered = true): array
    {
        [$idea, $task] = $this->thread($title, Repository::WORKSPACE_SLUG, ['is_idea' => true, 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id, ...$attributes], $description, $owner);

        if ($isAnswered) {
            $this->answered($idea, $task, 10, 14, $owner);
            $this->say($idea, $this->assistant("I drew it with made-up data.\n\nNext:\n\n- Show it on a phone\n- Try it with a large customer\n- Look for people who asked for this"));
        }

        if ($hasCover) {
            $this->sharedPage($task, Str::slug($title) . '.html', $title, "<p>{$description}</p><p>This page uses made-up data.</p>");
            $path = "{$task->id}/shared/idea-cover.png";
            Storage::disk('artifacts')->put($path, $this->picture($title, 1200, 750));
            Artifact::factory()->shared('idea-cover.png')->create(['yak_task_id' => $task->id, 'disk_path' => $path, 'size_bytes' => Storage::disk('artifacts')->size($path), 'created_at' => now()]);
        }

        return [$idea, $task];
    }
}
