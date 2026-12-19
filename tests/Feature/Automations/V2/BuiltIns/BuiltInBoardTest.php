<?php

use App\Enums\BuiltInAutomation;
use App\Models\Automation;
use App\Models\User;
use App\Services\Automations\BuiltInAutomations;
use Inertia\Testing\AssertableInertia as Assert;

it('opens the board of a built-in automation', function () {
    app(BuiltInAutomations::class)->ensureRows();
    $automation = Automation::query()->where('built_in', BuiltInAutomation::FlakyTests->value)->sole();

    expect($automation->tell_user_ids)->toBe([])->and($automation->allowed_writes)->toBe([]);

    $this->actingAs(User::factory()->admin()->create())->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page->component('Automations/Show')->where('automation.builtIn.key', BuiltInAutomation::FlakyTests->value)->etc());
});
