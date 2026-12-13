<?php

use App\Ai\Agents\TaskTitleAgent;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Tests\Support\WholeJobWorld;

function forwardedMail(User $from, string $subject, string $text): array
{
    return postmarkPayload(['From' => $from->email, 'FromFull' => ['Email' => $from->email, 'Name' => $from->name, 'MailboxHash' => ''], 'Subject' => $subject, 'TextBody' => $text, 'HtmlBody' => '']);
}

function startStory(object $test): void
{
    Mail::fake();
    $test->travelTo(now()->startOfSecond());
    config()->set('yak.thread_title_writer.enabled', true);
    TaskTitleAgent::fake(fn (string $prompt): string => str_starts_with($prompt, 'Plan:') ? 'Monthly report across four parts' : 'Monthly report export');
    $test->world = new WholeJobWorld;
    $test->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@acme.test']);
    $test->account = ClaudeAccount::factory()->system()->create(['is_default' => true]);

    foreach (['acme/api', 'acme/site', 'acme/docs'] as $slug) {
        $test->world->sandboxes->seed($slug);
        Repository::factory()->create(['slug' => $slug, 'name' => $slug, 'github_full_name' => $slug, 'git_url' => "https://github.com/{$slug}.git", 'ci_system' => 'github_actions', 'is_default' => $slug === 'acme/api']);
    }
}

function mainThread(): Thread
{
    return Thread::query()->withoutGlobalScopes()->whereNull('parent_thread_id')->orderBy('id')->firstOrFail();
}

/** @param array<string, string> $parts name => repository */
function planByEmail(object $test, array $parts, bool $needsJointTest = false): void
{
    $test->world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world) use ($parts, $needsJointTest): string {
        $world->tool($thread, 'propose_plan', ['headline' => 'Monthly report', 'needs_joint_test' => $needsJointTest, 'parts' => array_map(
            fn (string $name, string $repo): array => ['key' => $name, 'name' => $name, 'title' => "Part {$name}", 'brief' => "Do {$name}.", 'repo' => $repo, 'why' => 'It is needed.'],
            array_keys($parts), $parts,
        )]);

        return 'The plan is started.';
    });
    $test->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', forwardedMail($test->jane, 'Fwd: Monthly report', "In acme/api: please add a monthly report.\n\n---------- Forwarded message ---------\nFrom: Priya Shah <priya@acme.test>\nSubject: Monthly report\n\nWe need it."))->assertCreated();
    $test->world->settle();
}

/** A reply of Claude that commits a change to the file. */
function commits(string $file): Closure
{
    return function (Thread $thread, string $text, WholeJobWorld $world) use ($file): string {
        $world->sandboxes->commit($thread, $file, 'Change ' . $file . ' ' . uniqid());

        return "Changed {$file}.";
    };
}

function part(string $name): Thread
{
    return Thread::query()->withoutGlobalScopes()->where('name', $name)->firstOrFail();
}

/** Everything Claude was sent in the turns of a thread, the newest last. */
function textsSentTo(WholeJobWorld $world, string $name): Collection
{
    return collect($world->turns)->where('thread', $name)->pluck('text')->values();
}

/** @return Collection<int, string> */
function storyReportsOf(string $name): Collection
{
    return StackThreadMessage::query()->where('from_thread_id', part($name)->id)->orderBy('id')->get()->map(fn (StackThreadMessage $message): string => "{$message->kind->value}: {$message->text}");
}

function storyPullRequestOf(string $name): int
{
    return (int) part($name)->primaryRepository->pull_request_number;
}
