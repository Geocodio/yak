<?php

namespace App\Services\Automations\Tools;

use App\DataTransferObjects\YakToolResult;
use App\Enums\AutomationEffectKind;
use App\Models\AutomationReading;
use App\Models\Thread;
use App\Services\Automations\AutomationLedger;

/**
 * Serves the tool `record_reading`: a number from a run, for the chart of the automation.
 *
 * Owner: handoff
 */
class RecordReadingHandler
{
    /** A run that records more numbers than this is stuck in a loop. */
    private const int MOST_PER_RUN = 20;

    public function __construct(private readonly AutomationLedger $ledger) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Thread $thread, array $input): YakToolResult
    {
        $run = StartThreadHandler::runOf($thread);
        $name = mb_substr(trim((string) ($input['name'] ?? '')), 0, 100);
        $value = $input['value'] ?? null;
        $unit = isset($input['unit']) ? mb_substr(trim((string) $input['unit']), 0, 30) : null;

        if ($run === null) {
            return new YakToolResult(true, 'record_reading is only for a run of an automation.');
        }

        if ($name === '' || ! is_numeric($value) || ! is_finite((float) $value)) {
            return new YakToolResult(true, 'record_reading needs a name and a number as the value.');
        }

        if ($run->readings()->count() >= self::MOST_PER_RUN) {
            return new YakToolResult(true, 'This run recorded ' . self::MOST_PER_RUN . ' numbers already. Record the rest in the next run.');
        }

        $reading = AutomationReading::query()->create(['automation_id' => $run->automation_id, 'automation_run_id' => $run->id, 'repository' => $run->repository, 'name' => $name, 'value' => (float) $value, 'unit' => $unit === '' ? null : $unit]);
        $this->ledger->record($run, AutomationEffectKind::ReadingRecorded, 'reading', (string) $reading->id, ['name' => $name, 'value' => (float) $value, 'unit' => $reading->unit]);

        return new YakToolResult(false, "Recorded {$name} = {$value}" . ($reading->unit === null ? '' : " {$reading->unit}") . '.');
    }
}
