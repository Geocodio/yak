<?php

use App\Models\TaskRun;
use App\Models\Thread;
use Tests\Support\WholeJobWorld;

require_once __DIR__ . '/../../Support/WholeJobWorld.php';
require_once __DIR__ . '/StoryHelpers.php';

beforeEach(fn () => startStory($this));
afterEach(fn () => $this->world->clean());

it('takes one job with one pull request from the email to the merge', function (): void {
    $world = $this->world;
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'src/report.php', 'Add the monthly report');
        $world->tool($thread, 'request_walkthrough');

        return 'Added the monthly report.';
    });
    $mail = $this->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', forwardedMail($this->jane, 'Fwd: Monthly report', "In acme/api: please add a monthly report.\n\n---------- Forwarded message ---------\nFrom: Priya Shah <priya@acme.test>\nSubject: Monthly report\n\nWe need it."));
    $mail->assertCreated();
    $world->settle();

    $branch = (string) mainThread()->branch;
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'src/report.php', 'Fix the report test');

        return 'Fixed the test.';
    });
    $world->checks('acme/api', $branch, passed: false);
    $world->settle();
    $world->checks('acme/api', $branch, passed: true);
    $world->settle();

    // The recording runs and a person writes: it gives way.
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'src/report.php', 'Rename the column');

        return 'Renamed the column.';
    });
    $this->actingAs($this->jane)->post(route('threads.messages.store', mainThread()), ['message' => 'Call the column Total, please.'])->assertSessionHasNoErrors();
    $world->settle();
    $world->claude('main', fn (): string => 'Recorded the walkthrough.');
    $world->settle();
    $world->checks('acme/api', $branch, passed: true);
    $world->settle();

    $world->merge('acme/api', 101);
    $world->settle();
    $world->minutes(2);
    expect($this->world->jobErrors)->toBe([])
        ->and($this->world->github->pulls)->toHaveCount(1)
        ->and($this->world->github->pulls[0]['merged'])->toBeTrue()
        ->and(TaskRun::query()->count())->toBe(5)
        ->and(mainThread()->title)->toBe('Monthly report export')
        ->and(mainThread()->walkthrough_requested_at)->toBeNull()
        ->and(mainThread()->isOpen())->toBeFalse();
});
