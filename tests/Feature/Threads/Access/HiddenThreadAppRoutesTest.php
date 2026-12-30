<?php

use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Tests\Support\VisibilityRoutes;

it('refuses a stranger behind the lookup of a hidden thread on the phone app routes', function (array $names): void {
    ['thread' => $thread, 'placeholders' => $placeholders] = sweepThread();
    Route::bind('thread', fn (string $value): Thread => Thread::withoutGlobalScopes()->where('public_id', $value)->firstOrFail());
    $headers = phoneHeadersFor(User::factory()->create());
    $answers = [];

    foreach ($names as $name) {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        $response = appRouteSweepRequest($this, VisibilityRoutes::appThreadProbes()[$name], $thread->public_id, $headers, $placeholders);

        if ($response->status() !== 404) {
            $answers[$name] = $response->status();
        }
    }

    expect($answers)->toBe([]);
})->with(function (): iterable {
    // The file reads are in Files/FilesVisibilityTest.
    $probed = array_diff(array_keys(VisibilityRoutes::appThreadProbes()), ['app.threads.files.tree', 'app.threads.files.show', 'app.threads.files.search']);

    foreach (array_chunk($probed, 8) as $index => $names) {
        yield 'chunk ' . ($index + 1) . " from {$names[0]}" => [$names];
    }
});
