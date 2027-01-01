<?php

use App\Channels\Linear\LinearIssueClient;
use App\Models\LinearOauthConnection;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Linear\LinearTickets;
use App\Services\Threads\ThreadEventWindow;
use Database\Seeders\Redesign\DemoLinearIssueClient;
use Database\Seeders\RedesignDemoSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\InMemoryThreadEventWindow;

beforeEach(function (): void {
    Storage::fake('artifacts');
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
});

it('shows sample Linear tickets that stay there after the list grows old', function () {
    Http::preventStrayRequests();
    config(['yak.channels.linear.demo' => true]);
    app()->bind(LinearIssueClient::class, DemoLinearIssueClient::class);

    // A visit before the seed makes a person without a GitHub account, who would see no start screen.
    $visitor = User::factory()->create(['github_id' => null, 'github_login' => null, 'github_linked_at' => null]);

    app(RedesignDemoSeeder::class)->run();
    app(RedesignDemoSeeder::class)->run();

    expect(LinearOauthConnection::query()->count())->toBe(1)
        ->and(ThreadLinearIssue::query()->whereHas('thread')->pluck('identifier')->all())->toContain('ENG-231', 'ENG-240', 'ENG-236');

    $viewer = $visitor->refresh();
    $this->withoutVite()->actingAs($viewer)->get(route('home'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('welcome.hasRepository', true)->where('welcome.hasClaudeAccount', true));
    $tickets = app(LinearTickets::class);
    $tickets->read($viewer);
    $this->travel(5)->minutes();
    // The read of an old list queues a refresh, which runs at once here.
    $tickets->read($viewer);
    $list = $tickets->read($viewer);

    expect($list['connection'])->toBe('connected')
        ->and($list['fetched']['state'])->toBe('ready')
        ->and($list['fetched']['data']['tickets'])->toHaveCount(15)
        ->and($tickets->readTicket($viewer, 'ENG-244', isRetry: true))->not->toBeNull();

    foreach ($list['fetched']['data']['tickets'] as $ticket) {
        expect(app(LinearIssueClient::class)->ticketTextOrFail($ticket['identifier'])['identifier'])->toBe($ticket['identifier']);
    }
});

it('leaves Linear unconnected with the real client', function () {
    config(['yak.channels.linear.demo' => false]);

    app(RedesignDemoSeeder::class)->run();

    expect(LinearOauthConnection::query()->exists())->toBeFalse();
});
