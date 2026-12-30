<?php

use App\Models\Thread;
use Tests\Support\WholeJobWorld;

require_once __DIR__ . '/../../Support/WholeJobWorld.php';
require_once __DIR__ . '/StoryHelpers.php';

beforeEach(fn () => startStory($this));
afterEach(fn () => $this->world->clean());

it('takes a job with four parts from the email to the follow-up thread', function (): void {
    /** @var WholeJobWorld $world */
    $world = $this->world;
    config()->set('yak.threads.awake_cap', 3);

    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $answer = $world->tool($thread, 'propose_plan', [
            'headline' => 'Monthly report in four parts', 'needs_joint_test' => true,
            'parts' => [
                ['key' => 'api', 'name' => 'api', 'title' => 'Report endpoint', 'brief' => 'Add the endpoint.', 'repo' => 'acme/api', 'why' => 'The others read it.'],
                ['key' => 'export', 'name' => 'export', 'title' => 'Report export', 'brief' => 'Add the export.', 'repo' => 'acme/api', 'why' => 'Needs the endpoint.', 'merge_after' => ['api']],
                ['key' => 'site', 'name' => 'site', 'title' => 'Report page', 'brief' => 'Add the page.', 'repo' => 'acme/site', 'why' => 'Shows it.', 'merge_after' => ['api']],
                ['key' => 'docs', 'name' => 'docs', 'title' => 'Report docs', 'brief' => 'Write the docs.', 'repo' => 'acme/docs', 'why' => 'Last.', 'merge_after' => ['site']],
            ],
        ]);

        return 'The plan has four parts. ' . $answer;
    });
    $this->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', forwardedMail($this->jane, 'Fwd: Monthly report', "In acme/api: please add a monthly report.\n\n---------- Forwarded message ---------\nFrom: Priya Shah <priya@acme.test>\nSubject: Monthly report\n\nWe need it."))->assertOk();
    $world->settle();
    $world->minutes(11);

    // api finishes, export asks a question.
    $world->claude('api', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'src/endpoint.php', 'Add the endpoint');

        return 'The endpoint is there.';
    });
    $world->claude('export', function (Thread $thread, string $text, WholeJobWorld $world): Generator {
        $answer = yield 'Which export?';
        expect(json_encode($answer))->toContain('Monthly');
        $world->sandboxes->commit($thread, 'src/export.php', 'Add the export');

        return 'The export is there.';
    });
    $world->claude('site', fn (): string => 'API Error: 529 overloaded_error');
    $world->settle();
    $world->claude('docs', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'report.md', 'Write the docs');

        return 'The docs are written.';
    });
    $world->settle();
    $world->minutes(11);
    $world->claude('main', fn (): string => 'Two parts reported. Waiting for the rest.');
    $world->settle();

    $export = Thread::query()->withoutGlobalScopes()->where('name', 'export')->firstOrFail();
    $this->actingAs($this->jane)->post(route('threads.messages.store', $export), ['message' => 'Monthly'])->assertSessionHasNoErrors();
    $world->settle();

    // site goes on after its wait for the API.
    $world->claude('site', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'page.html', 'Add the page');

        return 'The page is there.';
    });
    $world->settle();

    // CI of api is red on its pull request; docs is green at once.
    $world->claude('api', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'src/endpoint.php', 'Fix the endpoint test');

        return 'Fixed the endpoint test.';
    });
    $branch = fn (string $name): string => (string) Thread::query()->withoutGlobalScopes()->where('name', $name)->value('branch');
    $world->checks('acme/api', $branch('api'), passed: false);
    $world->checks('acme/docs', $branch('docs'), passed: true);
    $world->settle();
    $world->claude('main', fn (): string => 'All four parts reported.');
    $world->checks('acme/api', $branch('api'), passed: true);
    $world->checks('acme/api', $branch('export'), passed: true);
    $world->checks('acme/site', $branch('site'), passed: true);
    $world->settle();

    // The joint test fails once at the page.
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->tool($thread, 'report_joint_test', ['passed' => false, 'summary' => 'The endpoint of api works, the page shows no total.', 'must_change' => ['site']]);

        return 'The page shows no total.';
    });
    $world->settle();
    $world->claude('site', function (Thread $thread, string $text, WholeJobWorld $world): string {
        expect($text)->toContain('the page shows no total');
        $world->sandboxes->commit($thread, 'page.html', 'Show the total');

        return 'The page shows the total.';
    });
    $world->settle();
    // The second test passes before GitHub reported the checks of the new commit of site.
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->tool($thread, 'report_joint_test', ['passed' => true, 'summary' => 'All four parts work together.']);

        return 'All four parts work together.';
    });
    $world->settle();
    expect(mainThread()->all_ready_notified_at)->toBeNull();
    $world->checks('acme/site', $branch('site'), passed: true);
    $world->settle();
    expect(mainThread()->all_ready_notified_at)->not->toBeNull();

    // docs works on a message while the first pull request is merged.
    $docs = Thread::query()->withoutGlobalScopes()->where('name', 'docs')->firstOrFail();
    $this->actingAs($this->jane)->post(route('threads.messages.store', $docs), ['message' => 'Add an example, please.'])->assertSessionHasNoErrors();
    $world->settle();
    $world->merge('acme/api', storyPullRequestOf('api'));
    $world->settle();
    expect(mainThread()->isOpen())->toBeTrue()->and($docs->refresh()->isOpen())->toBeTrue();
    $world->claude('docs', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'report.md', 'Add an example');

        return 'Added an example.';
    });
    $world->settle();
    $world->checks('acme/docs', $branch('docs'), passed: true);
    $world->settle();

    $world->claude('main', fn (): string => 'Docs has an example now.');
    $world->settle();

    foreach (['export' => 'acme/api', 'site' => 'acme/site', 'docs' => 'acme/docs'] as $name => $repo) {
        $world->merge($repo, storyPullRequestOf($name));
        $world->settle();
    }
    $world->minutes(75);
    expect(Thread::query()->withoutGlobalScopes()->get()->filter(fn (Thread $thread): bool => $thread->isOpen()))->toBeEmpty();

    $main = mainThread();
    $this->actingAs($this->jane)->post(route('threads.reopen', $main))->assertSessionHasNoErrors();
    $world->claude('main', fn (): string => 'It is all merged.');
    $this->actingAs($this->jane)->post(route('threads.messages.store', $main), ['message' => 'What is left?'])->assertSessionHasNoErrors();
    $world->settle();
    $world->minutes(65);

    $this->actingAs($this->jane)->post(route('threads.close', $main))->assertSessionHasNoErrors();
    $world->settle();

    $world->claude('follow-up', fn (): string => 'Nothing to change.');
    $this->actingAs($this->jane)->post(route('threads.store'), ['repo' => 'acme/api', 'mode' => 'fix', 'description' => 'Add a yearly report too.', 'follows' => $main->public_id])->assertSessionHasNoErrors();
    $world->settle();
    $repositories = collect($world->github->pulls)->pluck('repo')->sort()->values()->all();
    expect($world->jobErrors)->toBe([])
        ->and($repositories)->toBe(['acme/api', 'acme/api', 'acme/docs', 'acme/site'])
        ->and(collect($world->github->pulls)->every(fn (array $pull): bool => $pull['merged']))->toBeTrue();
});
