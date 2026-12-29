<?php

use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

it('renders each configuration page that moved under Settings', function () {
    Queue::fake();
    $this->withoutVite();
    $this->actingAs(User::factory()->create(['has_seen_setup_card_at' => now()]));

    $pages = [
        'prompts' => 'Prompts/Index', 'skills' => 'Skills/Index', 'mcp' => 'Settings/Connections', 'system' => 'System/Servers',
        'channels' => 'Channels/Index', 'profile.edit' => 'Settings/Profile', 'settings.linear' => 'Settings/Linear', 'settings.video' => 'Settings/Video',
    ];

    foreach ($pages as $route => $component) {
        $this->followingRedirects()->get(route($route))->assertOk()->assertInertia(fn (Assert $page) => $page->component($component));
    }
});
