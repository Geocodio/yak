<?php

use App\Ai\Agents\TaskTitleAgent;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Tests\Support\WholeJobWorld;

require_once __DIR__ . '/../../../Support/WholeJobWorld.php';

/**
 * A world with a person, the shared Claude account and the named repositories. The first one is the default.
 */
function reviewsG1Story(object $test, string ...$repositories): WholeJobWorld
{
    Mail::fake();
    config()->set('yak.thread_title_writer.enabled', true);
    TaskTitleAgent::fake(fn (): string => 'Monthly report export');
    $test->world = new WholeJobWorld;
    $test->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@acme.test']);
    ClaudeAccount::factory()->system()->create(['is_default' => true]);

    foreach ($repositories as $index => $slug) {
        $test->world->sandboxes->seed($slug);
        Repository::factory()->create(['slug' => $slug, 'name' => $slug, 'github_full_name' => $slug, 'git_url' => "https://github.com/{$slug}.git", 'ci_system' => 'github_actions', 'is_default' => $index === 0]);
    }

    return $test->world;
}

function reviewsG1Email(object $test): void
{
    $from = ['Email' => $test->jane->email, 'Name' => $test->jane->name, 'MailboxHash' => ''];
    $payload = postmarkPayload(['From' => $from['Email'], 'FromFull' => $from, 'Subject' => 'Monthly report', 'TextBody' => 'In acme/api: please add a monthly report.', 'HtmlBody' => '']);
    $test->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', $payload)->assertOk();
    $test->world->settle();
}

function reviewsG1Say(object $test, User $person, Thread $thread, string $text): void
{
    $test->actingAs($person)->post(route('threads.messages.store', $thread), ['message' => $text])->assertSessionHasNoErrors();
}

function reviewsG1Main(): Thread
{
    return Thread::query()->withoutGlobalScopes()->whereNull('parent_thread_id')->sole();
}

function reviewsG1Part(string $name): Thread
{
    return Thread::query()->withoutGlobalScopes()->where('name', $name)->sole();
}

/** A reply of Claude that commits a change to the file. */
function reviewsG1Commits(string $file): Closure
{
    return function (Thread $thread, string $text, WholeJobWorld $world) use ($file): string {
        $world->sandboxes->commit($thread, $file, "Change {$file}");

        return "Changed {$file}.";
    };
}

/** GitHub reports green checks for the branch of the thread. */
function reviewsG1Green(object $test, string $repository, Thread $thread): void
{
    $test->world->checks($repository, (string) $thread->refresh()->branch, passed: true);
    $test->world->settle();
}

/** A main thread that splits the job into one part for each name, in the repository `acme/{name}`. */
function reviewsG1Plan(object $test, array $names, bool $needsJointTest = false): void
{
    $test->world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world) use ($names, $needsJointTest): string {
        $world->tool($thread, 'propose_plan', ['headline' => 'Monthly report', 'needs_joint_test' => $needsJointTest, 'parts' => array_map(
            fn (string $name): array => ['key' => $name, 'name' => $name, 'title' => "Part {$name}", 'brief' => "Do {$name}.", 'repo' => "acme/{$name}", 'why' => 'It is needed.'],
            $names,
        )]);

        return 'The plan is started.';
    });
}
