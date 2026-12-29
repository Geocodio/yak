<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\Guardrails;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../BuiltIns/cases.php';

function versionsAreaFinishedRun(Automation $automation, string $repository): void
{
    AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => $repository, 'state' => AutomationRunState::Result, 'thread_id' => Thread::factory()->create()->id, 'finished_at' => now()]);
}

it('holds each repository to its limits', function (): void {
    builtInsAreaCases($this, [
        'keeps a limit only for a repository the automation runs in, and returns to the board' => [function (): void {
            Repository::factory()->create(['slug' => 'acme/app']);
            Repository::factory()->create(['slug' => 'acme/api']);
            $patch = fn (string $slug) => $this->actingAs($this->admin)->patch(route('automations.update', $this->automation), ['repository_mode' => 'list', 'repositories' => ['acme/app'], 'guardrails' => ['repositories' => [$slug => ['runs_per_day' => 2]]]]);

            $patch('acme/api')->assertSessionHasErrors('guardrails.repositories');
            $patch('acme/nowhere')->assertSessionHasErrors('guardrails.repositories');
            $patch('acme/app')->assertSessionHasNoErrors()->assertRedirect(route('automations.show', $this->automation));

            expect($this->automation->fresh()->guardrails['repositories'])->toBe(['acme/app' => ['runs_per_day' => 2]]);
        }],

        'holds a repository to its own runs a day, and the others to the automation' => [function (): void {
            $this->automation->update(['is_active' => true, 'is_draft' => false, 'daily_limit' => 4, 'repositories' => ['acme/app', 'acme/api'], 'guardrails' => ['repositories' => ['acme/app' => ['runs_per_day' => 1]]]]);
            versionsAreaFinishedRun($this->automation, 'acme/app');
            versionsAreaFinishedRun($this->automation, 'acme/api');
            $runner = app(AutomationRunner::class);

            expect($runner->skipReason($this->automation->fresh(), AutomationRunReason::Time, 'acme/app'))->toBe('The limit of 1 runs a day is used.')
                ->and($runner->skipReason($this->automation->fresh(), AutomationRunReason::Time, 'acme/api'))->toBeNull();
        }],

        'holds the daily limit of a card under the team ceiling' => [function (): void {
            Repository::factory()->create(['slug' => 'acme/app']);
            app(Guardrails::class)->saveTeam([], ['runs_per_day' => 2]);
            $this->automation->update(['is_active' => true, 'is_draft' => false, 'daily_limit' => 40]);
            versionsAreaFinishedRun($this->automation, 'acme/app');
            versionsAreaFinishedRun($this->automation, 'acme/app');

            expect(app(AutomationRunner::class)->skipReason($this->automation->fresh(), AutomationRunReason::Time, 'acme/app'))->toBe('The limit of 2 runs a day is used.');

            $this->automation->update(['is_active' => false]);
            $patch = fn (int $limit) => $this->actingAs($this->admin)->patch(route('automations.update', $this->automation), ['dailyLimit' => $limit]);
            $patch(3)->assertSessionHasErrors('dailyLimit');
            $patch(2)->assertSessionHasNoErrors();
        }],
    ], function (): void {
        Queue::fake();
        $this->admin = User::factory()->admin()->create();
        $this->automation = Automation::factory()->create(['created_by_user_id' => $this->admin->id, 'repository' => 'acme/app', 'repository_mode' => 'list', 'repositories' => ['acme/app']]);
    });
});
