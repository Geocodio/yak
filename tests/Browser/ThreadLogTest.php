<?php

use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

it('filters the thread log by source and opens a thread', function () {
    $this->actingAs(User::factory()->create());
    Thread::factory()->create(['title' => 'Linear thread', 'source' => 'linear', 'source_reference' => 'ENG-7', 'last_activity_at' => now()]);
    $sentry = Thread::factory()->create(['title' => 'Sentry thread', 'source' => 'sentry', 'last_activity_at' => now()->subHour()]);
    YakTask::factory()->running()->create(['thread_id' => $sentry->id]);

    $page = visit(route('threads.log'))
        ->assertSee('Linear thread')
        ->assertSee('Sentry thread')
        ->click('[data-testid="thread-log-view"]')
        ->click('[data-testid="view-filter"]')
        ->click('[data-testid="filter-source"]')
        ->click('[data-testid="filter-source-sentry"]')
        ->assertSee('Sentry thread')
        ->assertDontSee('Linear thread')
        ->assertScript("decodeURIComponent(location.search).includes('=sentry')", true)
        ->keys('[data-testid="filter-source-sentry"]', 'Escape')
        ->keys('[data-testid="filter-source"]', 'Escape')
        ->keys('[data-testid="view-filter"]', 'Escape')
        ->assertMissing('[data-testid="thread-log-view-menu"]')
        ->click('[data-testid="thread-log-row-' . $sentry->public_id . '"]')
        ->assertScript('location.pathname', '/threads/' . $sentry->public_id);

    $page->assertNoJavaScriptErrors();
});
