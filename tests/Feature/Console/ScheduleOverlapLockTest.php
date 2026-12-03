<?php

use Illuminate\Console\Scheduling\Schedule;

it('lets no overlap lock outlive a few runs of its command', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => $event->withoutOverlapping);

    expect($events)->not->toBeEmpty();

    foreach ($events as $event) {
        // A killed run keeps its lock until it expires; the 24-hour default stalled the sandbox sweep for a day.
        expect($event->expiresAt)->toBeLessThan(1440, "{$event->getSummaryForDisplay()} keeps the 24-hour overlap lock");
    }
});
