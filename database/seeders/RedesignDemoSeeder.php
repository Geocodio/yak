<?php

namespace Database\Seeders;

use App\Enums\ClaudeAccountKind;
use App\Enums\RepositoryPermission;
use App\Models\ClaudeAccount;
use App\Models\Device;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Carbon\CarbonImmutable;
use Database\Seeders\Redesign\BuildsDemoThreads;
use Database\Seeders\Redesign\MakesDemoFiles;
use Database\Seeders\Redesign\SeedsDemoIdeas;
use Database\Seeders\Redesign\SeedsDemoLinear;
use Database\Seeders\Redesign\SeedsDemoReviews;
use Database\Seeders\Redesign\SeedsDemoSettings;
use Database\Seeders\Redesign\SeedsDemoStack;
use Database\Seeders\Redesign\SeedsDemoThreads;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Neutral sample data for the redesigned thread page: one main thread that works end to end, more threads for the
 * sidebar and the cards, three team mates, connections and automations. Safe to run twice; never runs in production. The review states (`SeedsDemoReviews`) and the ideas (`SeedsDemoIdeas`) have their own marker, so a database seeded earlier gets them too.
 * Stored events come from the same publisher, projector and stack services the app uses. Each part of the story lives
 * in a trait in `Redesign/`.
 */
class RedesignDemoSeeder extends Seeder
{
    use BuildsDemoThreads;
    use MakesDemoFiles;
    use SeedsDemoIdeas;
    use SeedsDemoLinear;
    use SeedsDemoReviews;
    use SeedsDemoSettings;
    use SeedsDemoStack;
    use SeedsDemoThreads;

    private const string MARKER_NAME = 'add-team-invites';

    private const int HISTORY_MINUTES = 60;

    private CarbonImmutable $start;

    private User $jane;

    private User $priya;

    private User $sam;

    private ClaudeAccount $account;

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The demo seeder never runs in production.');
        }

        $this->start = CarbonImmutable::now()->subMinutes(self::HISTORY_MINUTES);

        try {
            if (! Thread::query()->withoutGlobalScopes()->where('name', self::MARKER_NAME)->exists()) {
                DB::transaction(function (): void {
                    $this->people();
                    $connections = $this->connections();
                    $stack = $this->stack();
                    $this->otherThreads();
                    $this->sharedWork();
                    $this->connectionUses($connections);
                    $this->automations($connections['analytics']);
                    $this->setClock(self::HISTORY_MINUTES);
                    $stack->forceFill(['last_activity_at' => $this->start->addMinutes(self::HISTORY_MINUTES - 2)])->save();
                });
            }

            $this->demoReviews();
            $this->demoIdeas();
            $this->demoLinear();
        } finally {
            $this->setNow(null);
        }
    }

    /**
     * The team, each with an account and a computer so that no setup bar shows, and the four repositories.
     */
    private function people(): void
    {
        $this->jane = $this->person('Jane Cooper', 'jane.cooper@example.com', isAdmin: true);
        $this->priya = $this->person('Priya Shah', 'priya.shah@example.com');
        $this->sam = $this->person('Sam Lee', 'sam.lee@example.com');
        $this->account = ClaudeAccount::factory()->create(['name' => 'Jane account', 'kind' => ClaudeAccountKind::SetupToken, 'owner_user_id' => $this->jane->id, 'is_default' => true, 'validated_at' => now()]);
        ClaudeAccount::factory()->system()->create(['name' => 'Team account', 'kind' => ClaudeAccountKind::SetupToken, 'is_default' => true, 'validated_at' => now()]);

        foreach ([$this->priya, $this->sam] as $person) {
            ClaudeAccount::factory()->create(['name' => "{$person->name} account", 'owner_user_id' => $person->id, 'is_default' => true, 'validated_at' => now()]);
        }

        foreach ([$this->jane, $this->priya, $this->sam] as $person) {
            Device::factory()->forUser($person)->create(['name' => 'laptop']);
        }

        foreach (['app' => 'App', 'mobile' => 'Mobile', 'website' => 'Website', 'docs' => 'Docs'] as $name => $label) {
            $repository = Repository::query()->firstOrCreate(['slug' => "acme-{$name}"], Repository::factory()->make(['slug' => "acme-{$name}", 'name' => $label, 'github_full_name' => "acme/{$name}", 'git_url' => "https://github.com/acme/{$name}.git", 'ci_system' => 'github_actions'])->getAttributes());

            foreach ([$this->jane, $this->priya, $this->sam] as $person) {
                app(RepositoryPeople::class)->rememberAdder($repository, $person, $person->is_admin ? RepositoryPermission::Admin : RepositoryPermission::Write);
            }

            // No GitHub app reads the demo repositories again, so this read must not grow old.
            $repository->update(['people_read_at' => now()->addYears(5)]);
        }

        if (! Repository::query()->where('slug', Repository::WORKSPACE_SLUG)->exists()) {
            Repository::factory()->workspace()->create();
        }
    }

    private function person(string $name, string $email, bool $isAdmin = false): User
    {
        $user = User::query()->where('email', $email)->first() ?? User::factory()->create(['name' => $name, 'email' => $email, 'is_admin' => $isAdmin]);
        // Without a GitHub account nobody sees a repository. The number belongs to no real account.
        $user->forceFill(['github_id' => $user->github_id ?? 9_000_000_000 + $user->id, 'github_login' => $user->github_login ?? Str::slug($name), 'github_linked_at' => $user->github_linked_at ?? now()])->save();

        return $user;
    }
}
