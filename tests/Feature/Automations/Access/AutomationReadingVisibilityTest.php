<?php

use App\DataTransferObjects\ConnectionAnswer;
use App\Http\Resources\AutomationRowData;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\User;
use App\Services\Automations\AutomationCheck;
use App\Services\Connections\ConnectionCaller;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $tools = [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]]];
    $this->billing = Connection::factory()->create(['name' => 'Billing', 'access' => 'chosen', 'tools' => $tools]);
    $this->billing->users()->attach($this->jane->id);
    $this->metrics = Connection::factory()->create(['name' => 'Metrics', 'tools' => $tools]);
    $this->automation = Automation::factory()->active()->check()->create([
        'created_by_user_id' => $this->jane->id,
        'claude_account_id' => ClaudeAccount::factory()->system()->create(['is_default' => true])->id,
        'check' => ['connectionId' => $this->billing->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100, 'window' => 5]],
    ]);
    $this->read = function (float $number, ?Closure $meanwhile = null): AutomationRun {
        $caller = $this->mock(ConnectionCaller::class);
        $caller->shouldReceive('call')->andReturnUsing(function () use ($number, $meanwhile): ConnectionAnswer {
            $meanwhile === null || $meanwhile();

            return new ConnectionAnswer((string) json_encode(['total' => $number]), false);
        });

        return app(AutomationCheck::class)->run($this->automation->refresh());
    };
    $this->changeCheck = fn (array $check) => $this->actingAs($this->jane)->patch(route('automations.update', $this->automation), ['check' => [...$this->automation->refresh()->check, ...$check]])->assertSessionHasNoErrors();
    $this->shown = fn (User $viewer): array => array_column(AutomationRowData::for($this->automation->refresh(), $viewer)['readings'], 'value');
});

it('shows the numbers of a check only for the check and the connection they came from', function () {
    accessAreaScenarios([
        'never shows the numbers of the earlier connection after the check moved to another one' => function (): void {
            $run = ($this->read)(42);
            expect($run->connection_id)->toBe($this->billing->id)->and(($this->shown)($this->jane))->toBe([42.0])->and(($this->shown)($this->priya))->toBe([]);

            ($this->changeCheck)(['connectionId' => $this->metrics->id]);
            expect(($this->shown)($this->priya))->toBe([]);

            ($this->read)(7);
            expect(($this->shown)($this->priya))->toBe([7.0])->and(($this->shown)($this->jane))->toBe([7.0]);
        },
        'does not show a number that does not say where it came from' => function (): void {
            AutomationRun::factory()->quiet()->create(['automation_id' => $this->automation->id, 'reading' => 42]);

            expect(($this->shown)($this->jane))->toBe([]);
        },
        'starts a new line of readings when the check changes' => function (): void {
            ($this->changeCheck)(['rule' => ['kind' => 'change', 'value' => 50, 'window' => 5]]);
            ($this->read)(10);
            ($this->changeCheck)(['path' => 'total ']);

            // Compared with the readings of the old check, 1000 would be news.
            ($this->changeCheck)(['tool' => 'read_report', 'path' => 'total', 'arguments' => ['report' => 'other']]);
            $run = ($this->read)(1000);

            expect($run->thread_id)->toBeNull()->and($this->automation->refresh()->check_state['readings'])->toEqual([1000])->and(($this->shown)($this->jane))->toBe([1000.0]);
        },
        'does not act on a number when the check changed while it was read' => function (): void {
            $run = ($this->read)(500, fn () => ($this->changeCheck)(['connectionId' => $this->metrics->id]));

            expect($run->thread_id)->toBeNull()->and($run->reading)->toBeNull()
                ->and(($this->shown)($this->jane))->toBe([]);
        },
    ], [$this->jane, $this->priya, $this->billing, $this->metrics, $this->automation], fn () => app()->forgetInstance(ConnectionCaller::class));
});
