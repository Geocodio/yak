<?php

namespace App\Services\Automations;

use App\DataTransferObjects\StepGateResult;
use App\Models\Automation;
use App\Models\Repository;
use App\Services\Automations\Steps\AutomationSteps;
use App\Services\Automations\Steps\ConnectionCheckStep;
use App\Services\Automations\Steps\ScriptStep;
use App\Services\Automations\Steps\StepFailed;
use App\Services\Automations\Steps\StepPayload;
use App\Services\Automations\Steps\WorkItem;
use Throwable;

/**
 * Runs the steps of an automation before its agent and says whether the agent has anything to do. The items of all
 * steps become the payload of the run; no items means the agent does not start.
 */
class AutomationStepGate
{
    public function run(Automation $automation, string $repository, bool $isDryRun): StepGateResult
    {
        /** @var list<array<string, mixed>> $steps */
        $steps = $automation->steps ?? [];

        if ($steps === []) {
            return new StepGateResult(true, null, '');
        }

        $repositoryRow = Repository::query()->where('slug', $repository)->first();

        if ($repositoryRow === null) {
            return new StepGateResult(false, null, "Yak does not know the repository {$repository}.");
        }

        /** @var list<WorkItem> $items */
        $items = [];
        $said = [];
        $script = null;

        foreach ($steps as $entry) {
            $name = (string) ($entry['step'] ?? '');

            if (! AutomationSteps::exists($name)) {
                $said[] = "There is no step named {$name}.";

                continue;
            }

            $step = null;

            try {
                $step = AutomationSteps::make($name);
                $settings = AutomationSteps::settingsFor($name, (array) ($entry['settings'] ?? []));

                // A step that calls a connection does so as the person the automation acts for, never as whoever the card names.
                if ($step instanceof ConnectionCheckStep) {
                    $settings['as_user_id'] = $automation->created_by_user_id;
                }

                $found = $step->items($repositoryRow, $settings, $isDryRun, function (string $line) use (&$said): void {
                    $said[] = $line;
                });
            } catch (StepFailed $exception) {
                return new StepGateResult(false, null, $exception->getMessage(), hasFailed: true, script: $step instanceof ScriptStep ? $step->result : $script);
            } catch (Throwable $exception) {
                report($exception);

                return new StepGateResult(false, null, "The step \"{$name}\" failed, so nothing started.", hasFailed: true, script: $script);
            }

            if ($step instanceof ScriptStep) {
                $script = $step->result;

                // Exit 78 stops the run, whatever the other steps found: the script has the last word on whether to go on.
                if ($script?->exitCode === ScriptStep::NOTHING_TO_DO) {
                    return new StepGateResult(false, null, (string) end($said), script: $script);
                }
            }

            array_push($items, ...$found);
        }

        if ($items === []) {
            return new StepGateResult(false, null, $said === [] ? 'The steps found nothing to work on.' : implode(' ', array_unique($said)), script: $script);
        }

        return new StepGateResult(true, StepPayload::text($items), count($items) === 1 ? 'The steps found 1 item.' : 'The steps found ' . count($items) . ' items.', script: $script);
    }
}
