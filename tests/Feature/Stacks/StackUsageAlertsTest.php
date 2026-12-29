<?php

use App\Events\StackThresholdReached;
use App\Mail\ThreadNoticeMail;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\StackUsagePush;
use App\Services\Stacks\StackUsage;
use App\Services\Stacks\StackUsageAlerts;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    Event::fake([StackThresholdReached::class]);
    $this->owner = User::factory()->create();
    $this->root = Thread::factory()->private($this->owner)->create(['title' => 'Secret migration']);
});

function stackRuns(Thread $thread, int $count, array $attributes = []): void
{
    TaskRun::factory()->count($count)->create(['thread_id' => $thread->id, 'recorded_cost_usd' => 0.5, ...$attributes]);
}

it('alerts at 50 turns once', function () {
    stackRuns($this->root, 50);

    expect(app(StackUsageAlerts::class)->check($this->root))->toHaveCount(1);
    Mail::assertSent(ThreadNoticeMail::class, 1);
    Event::assertDispatched(StackThresholdReached::class, fn ($event) => $event->threshold === 'turns' && $event->mark === 1);
});

it('stays silent however long a stack is open', function () {
    stackRuns($this->root, 1, ['started_at' => now()->subHours(66), 'finished_at' => null]);

    expect(app(StackUsageAlerts::class)->check($this->root))->toBe([]);
    Mail::assertNothingOutgoing();
});

it('alerts at 12 children', function () {
    Thread::factory()->child($this->root)->count(12)->create();

    app(StackUsageAlerts::class)->check($this->root);

    Event::assertDispatched(StackThresholdReached::class, fn ($event) => $event->threshold === 'children');
});

it('does not alert twice for the same mark', function () {
    stackRuns($this->root, 50);
    $alerts = app(StackUsageAlerts::class);

    $alerts->check($this->root->fresh());

    expect($alerts->check($this->root->fresh()))->toBe([]);
    Mail::assertSent(ThreadNoticeMail::class, 1);

    stackRuns($this->root, 50);
    expect($alerts->check($this->root->fresh()))->toHaveCount(1);
});

it('names a private stack in the email', function () {
    stackRuns($this->root, 50);

    app(StackUsageAlerts::class)->check($this->root);

    Mail::assertSent(ThreadNoticeMail::class, fn (ThreadNoticeMail $mail) => $mail->envelope()->subject === '50 turns so far: Secret migration'
        && str_contains($mail->render(), 'have run 50 turns'));
});

it('uses a generic title for a stack that read a sensitive connection', function () {
    readsSensitiveConnection($this->root);
    stackRuns($this->root, 50);

    app(StackUsageAlerts::class)->check($this->root);

    Mail::assertSent(ThreadNoticeMail::class, fn (ThreadNoticeMail $mail) => $mail->envelope()->subject === 'A private thread needs you'
        && ! str_contains($mail->render(), 'Secret migration') && ! str_contains($mail->render(), '50 turns'));
});

it('does not stop any run', function () {
    stackRuns($this->root, 50, ['finished_at' => null]);
    $before = TaskRun::query()->whereNull('finished_at')->count();

    app(StackUsageAlerts::class)->check($this->root);

    expect(TaskRun::query()->whereNull('finished_at')->count())->toBe($before);
});

it('sums turns, cost and children across the stack', function () {
    $child = Thread::factory()->child($this->root)->create();
    stackRuns($this->root, 2);
    stackRuns($child, 3);

    expect(app(StackUsage::class)->for($this->root))->toMatchArray(['turnCount' => 5, 'costUsd' => 2.5, 'childCount' => 1]);
});

it('sends a stack usage web push when a mark is crossed', function () {
    stackRuns($this->root, 50);
    $this->mock(StackUsagePush::class)->shouldReceive('send')->once()->with(Mockery::on(fn ($thread) => $thread->is($this->root)), 'its stack has run 50 turns. Nothing was paused.')->andReturn(1);

    app(StackUsageAlerts::class)->check($this->root);
});

it('does not push again for the same mark', function () {
    stackRuns($this->root, 50);
    $this->mock(StackUsagePush::class)->shouldReceive('send')->once()->andReturn(1);
    $alerts = app(StackUsageAlerts::class);

    $alerts->check($this->root->fresh());
    $alerts->check($this->root->fresh());
});

it('still notifies and dispatches when the push throws', function () {
    stackRuns($this->root, 50);
    $this->mock(StackUsagePush::class)->shouldReceive('send')->once()->andThrow(new RuntimeException('push down'));

    expect(app(StackUsageAlerts::class)->check($this->root))->toHaveCount(1);
    Mail::assertSent(ThreadNoticeMail::class, 1);
    Event::assertDispatched(StackThresholdReached::class);
});

it('names the mark and links the thread in the email', function () {
    $root = Thread::factory()->create(['title' => 'Tidy the exports', 'owner_user_id' => $this->owner->id]);
    Thread::factory()->child($root)->count(12)->create();
    stackRuns($root, 50);

    app(StackUsageAlerts::class)->check($root);

    $mails = Mail::sent(ThreadNoticeMail::class);
    expect($mails->map(fn (ThreadNoticeMail $mail): string => $mail->envelope()->subject)->all())
        ->toBe(['50 turns so far: Tidy the exports', '12 sub-threads so far: Tidy the exports']);
    $mails->each(fn (ThreadNoticeMail $mail) => $mail->assertSeeInHtml(route('threads.show', $root)));
});
