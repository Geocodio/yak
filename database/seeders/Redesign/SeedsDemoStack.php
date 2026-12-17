<?php

namespace Database\Seeders\Redesign;

use App\Enums\DiffFileStatus;
use App\Enums\NoteSurface;
use App\Enums\StackThreadMessageKind;
use App\Enums\StopKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Models\EmailMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadEvent;
use App\Models\ThreadNote;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\YakTask;
use App\Services\Plans\ChoiceOffers;
use App\Services\Stacks\ChildCardPublisher;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The main story: one email starts a main thread, its plan has four parts in four repositories, and every part is
 * in a different state. Moments are minutes after `$start`; the clock only moves forward, so each part that is done
 * stopped working before it was done, and the main thread's conversation reads in the order it happened.
 */
trait SeedsDemoStack
{
    /** @var array<string, Thread> */
    private array $children = [];

    private function stack(): Thread
    {
        [$root, $rootTask] = $this->startFromEmail();
        $this->planAndStart($root);
        $this->setClock(18);
        $this->message($this->children['mobile'], $this->children['app'], StackThreadMessageKind::Message, 'Please return the invite id from the create call. The mobile app needs it to show pending invites.');
        $this->finishApp();
        $this->finishWebsite();
        $this->failMobile();
        $this->finishDocs();

        $this->setClock(45);
        $this->say($root, $this->assistant('App and Docs have pull requests with passing or running checks. Mobile failed, and Website waits for your answer about the pricing page.'));
        $this->checklist($root);

        return $root;
    }

    /**
     * @return array{0: Thread, 1: YakTask}
     */
    private function startFromEmail(): array
    {
        $this->setClock(0);
        $text = "Can you work through this today? Thanks\n\n---\n\n---------- Forwarded message ---------\nFrom: Priya Shah <priya.shah@example.com>\nDate: Sun, Dec 6, 2026 at 7:03 PM\nSubject: Team invites\nTo: Jane Cooper <jane.cooper@example.com>\n\nHi Jane,\n\nThree things came up this week:\n\n• An admin cannot invite teammates by email yet\n• The mobile app does not show pending invites\n• The docs do not explain how invites work\n\nThis is what a customer sent us: [Image #1]\n\nCan someone look at them today?\nPriya";
        [$root, $task] = $this->thread('Add team invites', 'acme-app', [
            'name' => self::MARKER_NAME, 'source' => ThreadSource::Email, 'opens_pull_request' => true, 'model' => 'opus',
        ], $text, $this->jane);
        $this->inlinePicture($task, 'Invite a teammate');
        EmailMessage::query()->create(['message_id' => '<team-invites-1@example.test>', 'yak_task_id' => $task->id, 'direction' => EmailMessage::DIRECTION_INBOUND]);
        $run = $this->run_($root, $task, 0, 9, TurnState::Completed);
        $this->prompt($root, $run, $text, $this->jane);

        $this->setClock(4);
        $this->work($root, 40);
        $this->say($root, $this->assistant('All three are real. The change reaches four repositories, so I made a plan with one part for each.'));

        return [$root, $task];
    }

    private function planAndStart(Thread $root): void
    {
        $this->setClock(9);
        $plan = ThreadPlan::factory()->create([
            'thread_id' => $root->id, 'headline' => 'Add team invites in four repositories', 'started_at' => $this->start->addMinutes(9), 'started_by_user_id' => $this->jane->id,
            'needs_joint_test' => true,
        ]);
        $parts = [
            ['app', 'App', 'Add the invite endpoint and the invite dialog', 'acme-app', 'Add an endpoint that sends an invite by email, and a dialog in the team settings to use it.', [], 'The other parts call its new endpoint.'],
            ['mobile', 'Mobile', 'Show pending invites', 'acme-mobile', 'Show the pending invites of a team in the mobile app.', ['app'], null],
            ['website', 'Website', 'Mention team invites on the pricing page', 'acme-website', 'Add a short section about team invites to the pricing page.', ['app'], null],
            ['docs', 'Docs', 'Document team invites', 'acme-docs', 'Write the page that explains how to invite a teammate.', ['app'], null],
        ];

        foreach ($parts as $position => [$key, $name, $title, $repo, $brief, $mergeAfter, $why]) {
            $child = Thread::factory()->child($root)->create([
                'title' => $title, 'name' => $key, 'repo' => $repo, 'model' => 'sonnet', 'brief' => $brief, 'created_by_user_id' => $this->jane->id,
                'claude_account_id' => $this->account->id, 'branch' => "yak/team-invites-{$key}", 'last_activity_at' => $this->start->addMinutes(9),
                'queued_for_slot_at' => $key === 'docs' ? $this->start->addMinutes(9) : null,
            ]);
            $child->repositories()->create(['repo' => $repo, 'role' => 'primary', 'sandbox_path' => '/workspace', 'branch' => $child->branch, 'merge_position' => $position + 1, 'merge_reason' => $why]);
            ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id, 'key' => $key, 'position' => $position + 1, 'name' => $name, 'title' => $title, 'repo' => $repo, 'brief' => $brief, 'merge_after' => $mergeAfter, 'child_thread_id' => $child->id, 'model' => 'sonnet', 'why' => $why, 'sent_back_at' => $key === 'mobile' ? $this->start->addMinutes(9) : null]);
            $this->stackEvent($root, $child, 'sent', 'brief', $brief, 9);
            $this->children[$key] = $child;
        }
    }

    private function finishApp(): void
    {
        $app = $this->children['app'];
        $this->setClock(10);
        $task = $this->childTask($app, 10, 24);
        $this->openChildConversation($app, $task, 10, 24, 'Added the invite endpoint and the invite dialog, with tests.');
        $this->setClock(22);
        $this->pullRequest($app, 128, 5, 142, 9, 22, 'passing', 26);
        $this->diff($app, [
            ['app/Http/Controllers/InviteController.php', DiffFileStatus::Added, 48, 0, "@@ -0,0 +1,6 @@\n+<?php\n+\n+class InviteController\n+{\n+    public function store(StoreInviteRequest \$request): Response {}\n+}\n"],
            ['app/Http/Requests/StoreInviteRequest.php', DiffFileStatus::Added, 22, 0, "@@ -0,0 +1,3 @@\n+<?php\n+\n+class StoreInviteRequest {}\n"],
            ['routes/web.php', DiffFileStatus::Modified, 2, 0, "@@ -41 +41,3 @@\n Route::get('team', TeamController::class);\n+Route::post('team/invites', [InviteController::class, 'store']);\n+Route::delete('team/invites/{invite}', [InviteController::class, 'destroy']);\n"],
            ['resources/js/team/InviteDialog.tsx', DiffFileStatus::Added, 54, 0, "@@ -0,0 +1,2 @@\n+export function InviteDialog() {}\n+\n"],
            ['tests/Feature/InviteTest.php', DiffFileStatus::Added, 16, 9, "@@ -1 +1,2 @@\n-old\n+new\n+newer\n"],
        ]);
        $this->setClock(24);
        $row = $this->message($app, $app->rootThread(), StackThreadMessageKind::Result, 'Added the invite endpoint and the invite dialog, with tests.');
        app(ChildCardPublisher::class)->publishResult($row);
        $this->stackEvent($app->rootThread(), $app, 'received', 'result', $row->text, 140);
        $this->setClock(25);
        $this->walkthrough($app, $app->pullRequestTask() ?? throw new RuntimeException('The demo app thread has no task.'), (int) ThreadEvent::query()->where('thread_id', $app->id)->max('sequence'));
        $this->setClock(27);
        $app->pullRequestTask()?->forceFill(['pr_url' => 'https://github.com/acme/app/pull/128'])->save();
    }

    private function finishWebsite(): void
    {
        $website = $this->children['website'];
        $this->setClock(10);
        $task = $this->childTask($website, 10, 28);
        $this->openChildConversation($website, $task, 10, 28, 'Added the section and opened the pull request. One thing needs your decision.');
        $this->setClock(26);
        $this->pullRequest($website, 77, 2, 36, 2, 26, 'passing', 30);
        $this->diff($website, [
            ['resources/views/pricing.blade.php', DiffFileStatus::Modified, 30, 2, "@@ -20 +20,3 @@\n <h2>Plans</h2>\n+<h3>Team invites</h3>\n+<p>Invite as many teammates as you need.</p>\n"],
            ['resources/css/pricing.css', DiffFileStatus::Modified, 6, 0, "@@ -1 +1,2 @@\n .pricing { padding: 0; }\n+.invites { margin: 2rem 0; }\n"],
        ]);
        $this->sharedFiles($website, $task);

        $this->setClock(31);
        $question = 'Should the pricing page say that invites are free on every plan?';
        $website->forceFill(['open_questions' => [['id' => (string) Str::uuid(), 'userId' => $this->jane->id, 'runId' => null, 'questions' => [['text' => $question, 'options' => ['Yes, on every plan', 'Only on paid plans']]]]]])->save();
        $this->message($website, $website->rootThread(), StackThreadMessageKind::Question, $question);
        $website->forceFill(['current_step' => 'Waits for your answer', 'steps' => [['title' => 'Find the pricing page', 'state' => 'done'], ['title' => 'Write the section', 'state' => 'done'], ['title' => 'Check the pricing wording', 'state' => 'active']]])->save();
        app(ChildCardPublisher::class)->publish($website);
    }

    private function failMobile(): void
    {
        $mobile = $this->children['mobile'];
        $this->setClock(10);
        $task = $this->childTask($mobile, 10, 26);
        $this->openChildConversation($mobile, $task, 10, 26, 'Added the list of pending invites and opened the pull request.');
        $this->setClock(24);
        $this->pullRequest($mobile, 41, 3, 96, 11, 24, 'failing', 29);
        $this->diff($mobile, [
            ['src/screens/PendingInvites.tsx', DiffFileStatus::Added, 70, 0, "@@ -0,0 +1,2 @@\n+export function PendingInvites() {}\n+\n"],
            ['src/api/invites.ts', DiffFileStatus::Added, 18, 0, "@@ -0,0 +1,2 @@\n+export const listInvites = () => {};\n+\n"],
            ['src/screens/Team.tsx', DiffFileStatus::Modified, 8, 11, "@@ -4 +4 @@\n-old\n+new\n"],
        ]);

        $this->setClock(30);
        $failed = YakTask::factory()->failed()->create(['thread_id' => $mobile->id, 'repo' => $mobile->repo, 'source' => YakTask::SOURCE_STACK, 'started_by_user_id' => $this->jane->id, 'description' => 'Fix the failing checks', 'started_at' => $this->start->addMinutes(30), 'completed_at' => $this->start->addMinutes(34), 'error_log' => 'The sandbox stopped before the fix was pushed.', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'The sandbox stopped before the fix for the failing checks was pushed.']);
        $this->run_($mobile, $failed, 30, 34, TurnState::Failed);
        $this->setClock(34);
        $this->message($mobile, $mobile->rootThread(), StackThreadMessageKind::Failure, 'The sandbox stopped before the fix for the failing checks was pushed.');
        $mobile->forceFill(['current_step' => null, 'steps' => [['title' => 'Add the list', 'state' => 'done'], ['title' => 'Open the pull request', 'state' => 'done'], ['title' => 'Fix the failing checks', 'state' => 'active']]])->save();
        app(ChildCardPublisher::class)->publish($mobile);
    }

    private function finishDocs(): void
    {
        $docs = $this->children['docs'];
        $this->setClock(18);
        $docs->forceFill(['queued_for_slot_at' => null])->save();
        $task = $this->childTask($docs, 18, 44);
        $this->openChildConversation($docs, $task, 18, 44, 'Wrote the page about team invites.');
        $this->setClock(42);
        $this->pullRequest($docs, 19, 2, 58, 0, 42, 'pending', null);
        $this->diff($docs, [
            ['docs/teams/invites.md', DiffFileStatus::Added, 54, 0, "@@ -0,0 +1,3 @@\n+# Invite a teammate\n+\n+Open the team settings and choose Invite.\n"],
            ['docs/_sidebar.md', DiffFileStatus::Modified, 4, 0, "@@ -9 +9,2 @@\n * [Teams](teams/index.md)\n+  * [Invites](teams/invites.md)\n"],
        ]);
        $this->setClock(44);
        $row = $this->message($docs, $docs->rootThread(), StackThreadMessageKind::Result, 'Wrote the page about team invites.');
        app(ChildCardPublisher::class)->publishResult($row);
        $this->stackEvent($docs->rootThread(), $docs, 'received', 'result', $row->text, 260);
    }

    /**
     * The task of a part and its one finished turn.
     */
    private function childTask(Thread $child, int $startMinute, int $endMinute): YakTask
    {
        $task = YakTask::factory()->success()->create([
            'thread_id' => $child->id, 'repo' => $child->repo, 'source' => YakTask::SOURCE_STACK, 'started_by_user_id' => $this->jane->id, 'description' => (string) $child->brief, 'started_at' => $this->start->addMinutes($startMinute),
            'completed_at' => $this->start->addMinutes($endMinute), 'branch_name' => $child->branch, 'pr_url' => null, 'result_summary' => null,
        ]);
        $this->run_($child, $task, $startMinute, $endMinute, TurnState::Completed);

        return $task;
    }

    private function openChildConversation(Thread $child, YakTask $task, int $startMinute, int $endMinute, string $summary): void
    {
        $run = TaskRun::query()->where('thread_id', $child->id)->latest('id')->firstOrFail();
        $this->prompt($child, $run, (string) $child->brief, $this->jane);
        $this->work($child, 8);
        $this->say($child, $this->assistant($summary));
        $child->forceFill([
            'result_summary' => $summary, 'current_step' => null, 'last_activity_at' => $this->start->addMinutes($endMinute),
            'sandbox_state' => ThreadSandboxState::Paused, 'sandbox_container' => "demo-{$child->id}",
            'steps' => [['title' => 'Read the code', 'state' => 'done'], ['title' => 'Make the change', 'state' => 'done'], ['title' => 'Run the tests', 'state' => 'done'], ['title' => 'Open the pull request', 'state' => 'done']],
        ])->save();
    }

    private function pullRequest(Thread $child, int $number, int $files, int $additions, int $deletions, int $openedAt, string $checks, ?int $checksFinishedAt): void
    {
        $fullName = (string) Repository::query()->where('slug', $child->repo)->value('github_full_name');
        $child->primaryRepository?->forceFill([
            'pull_request_number' => $number, 'pull_request_state' => 'open', 'pull_request_url' => "https://github.com/{$fullName}/pull/{$number}", 'pull_request_title' => $child->title,
            'pull_request_opened_at' => $this->start->addMinutes($openedAt), 'ci_status' => $checks, 'additions' => $additions, 'deletions' => $deletions, 'changed_files' => $files,
            'ci_started_at' => $this->start->addMinutes($openedAt), 'ci_finished_at' => $checksFinishedAt === null ? null : $this->start->addMinutes($checksFinishedAt),
        ])->save();
        $child->pullRequestTask()?->forceFill(['pr_url' => "https://github.com/{$fullName}/pull/{$number}"])->save();
        $child->forceFill(['result_summary' => $child->result_summary])->save();
    }

    /**
     * The captured difference of a part: its files with their patches.
     *
     * @param  list<array{0: string, 1: DiffFileStatus, 2: int, 3: int, 4: string}>  $files
     */
    private function diff(Thread $child, array $files): void
    {
        $additions = array_sum(array_column($files, 2));
        $deletions = array_sum(array_column($files, 3));
        $diff = ThreadDiff::factory()->create(['thread_id' => $child->id, 'files_count' => count($files), 'additions' => $additions, 'deletions' => $deletions]);

        foreach ($files as [$path, $status, $added, $removed, $patch]) {
            ThreadDiffFile::factory()->create(['thread_diff_id' => $diff->id, 'path' => $path, 'status' => $status, 'additions' => $added, 'deletions' => $removed, 'patch' => $patch]);
        }
    }

    /**
     * Two pages to pick from, offered as a choice, and a note of a person on one of them.
     */
    private function sharedFiles(Thread $website, YakTask $task): void
    {
        $this->setClock(29);
        $first = $this->sharedPage($task, 'invites-short.html', 'Invite your team', '<p>Invite as many teammates as you need.</p>');
        $this->sharedPage($task, 'invites-steps.html', 'Invite your team in three steps', '<ol><li>Open the team settings</li><li>Choose Invite</li><li>Type an email address</li></ol>');
        app(ChoiceOffers::class)->offer($website, ['question' => 'Which invite section do you like more?', 'first' => ['title' => 'One short paragraph', 'path' => 'invites-short.html'], 'second' => ['title' => 'Three short steps', 'path' => 'invites-steps.html']]);
        ThreadNote::factory()->create([
            'thread_id' => $website->id, 'author_user_id' => $this->jane->id, 'author_name' => $this->jane->name, 'number' => 1, 'surface' => NoteSurface::SharedFile, 'body' => 'Make this heading sound less formal.',
            'anchor' => ['artifactId' => (string) $first->public_id, 'fileName' => 'invites-short.html', 'version' => 1, 'yakId' => null, 'selector' => 'h1', 'tag' => 'h1', 'text' => 'Invite your team', 'elementPath' => 'html > body > h1', 'claudeYakId' => null],
        ]);
        $website->forceFill(['last_note_number' => 1])->save();
    }

    /**
     * The checklist of the plan: three things to check, one of them already done.
     */
    private function checklist(Thread $root): void
    {
        $root->plan?->forceFill(['checklist' => [
            ['text' => 'Open the invite dialog on the preview', 'target' => 'preview', 'repo' => null, 'doneAt' => null, 'doneByUserId' => null],
            ['text' => 'Read the App pull request', 'target' => 'pull_request', 'repo' => 'acme-app', 'doneAt' => $this->start->addMinutes(27)->toIso8601String(), 'doneByUserId' => $this->jane->id],
            ['text' => 'Skim the changed files', 'target' => 'files', 'repo' => null, 'doneAt' => null, 'doneByUserId' => null],
        ]])->save();
    }
}
