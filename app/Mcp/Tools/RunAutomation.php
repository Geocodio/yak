<?php

namespace App\Mcp\Tools;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Automation;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationSwitch;
use App\Services\Threads\ThreadAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('run_automation')]
#[Description('Run one automation now, as the Try button does. Pass the id and the revision that list_automations returned. Answers with the thread the run works in.')]
class RunAutomation extends YakTool
{
    public function __construct(
        private readonly AutomationAccess $access,
        private readonly AutomationSwitch $switch,
        private readonly AutomationRunner $runner,
        private readonly ThreadAccess $threads,
    ) {}

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['automation' => $schema->string()->required(), 'revision' => $schema->string()->required()];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $person = $caller->requirePerson();
        $reference = $request->get('automation');
        $revision = $request->get('revision');
        $automation = is_string($reference) ? $this->access->visibleTo(Automation::query(), $person)->where('public_id', $reference)->first() : null;

        if ($automation === null) {
            throw new ToolRefused('No automation with that id. Call list_automations for the ids you may see.');
        }

        try {
            $ready = $this->switch->readyForTry($automation, $person, is_string($revision) ? $revision : null);
            $run = $this->runner->start($ready, AutomationRunReason::Manual, pressedBy: $person, repository: $this->runner->tryRepository($ready, $person), stepsInBackground: true);
        } catch (AuthorizationException) {
            throw new ToolRefused('You may not run this automation. Ask the person it acts for, or an admin.');
        } catch (ValidationException $invalid) {
            if (isset($invalid->errors()['revision'])) {
                throw new ToolRefused('The automation changed. Call list_automations for the current revision.');
            }

            throw $invalid;
        }

        if ($run->state === AutomationRunState::Waiting) {
            return Response::text("Started run {$run->id} of {$automation->name}. Its steps run first, then its thread opens.");
        }

        $thread = $run->state === AutomationRunState::Running ? $run->thread : null;

        if ($thread === null) {
            return Response::error($run->headline ?? 'The run did not start. Try again.');
        }

        if (! $caller->thread?->is($thread)) {
            ToolAttribution::record($caller, $thread, 'automation.run', ['text' => $automation->name]);
        }

        $where = $this->threads->canSee($person, $thread) ? " It works in thread {$thread->public_id}." : '';

        return Response::text("Started run {$run->id} of {$automation->name}.{$where}");
    }
}
