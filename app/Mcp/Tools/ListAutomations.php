<?php

namespace App\Mcp\Tools;

use App\Http\Resources\AutomationRowData;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Services\Automations\AutomationAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_automations')]
#[Description('The automations you may see: id, name, on or off, current revision and the last run. Read only. Use the id and revision with run_automation or automation_runs.')]
class ListAutomations extends YakTool
{
    public function __construct(private readonly AutomationAccess $access) {}

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $person = $caller->requirePerson();
        $automations = $this->access->visibleTo(Automation::query(), $person)->orderBy('name')->limit(100)->get();

        $lines = $automations->map(function (Automation $automation) use ($person, $caller): string {
            $state = $automation->is_active ? 'on' : 'off';

            if (! $this->access->mayReadDetails($automation, $person)) {
                return "Automation {$automation->public_id}: {$automation->name} ({$state}). Private, details are hidden.";
            }

            $last = $this->access->openRuns($automation, $person)->with('thread')->latest('id')->first();
            $lastText = $last === null ? 'no runs yet' : self::runText(self::markFor($last, $caller));

            return "Automation {$automation->public_id}: {$automation->name} ({$state}). Revision {$automation->revision()}. Last run: {$lastText}";
        });

        return Response::text($lines->isEmpty() ? 'No automations.' : $lines->implode("\n"));
    }

    /**
     * The run as the caller may read it: a run's headline and thread go into a calling thread only when it may read the run's thread.
     *
     * @return array{id: int, state: string, headline: ?string, at: string, threadId: ?string}
     */
    public static function markFor(AutomationRun $run, ToolCaller $caller): array
    {
        $mark = AutomationRowData::mark($run, $caller->requirePerson());

        if ($mark['threadId'] === null) {
            return $mark;
        }

        try {
            ThreadTarget::read($caller, $mark['threadId']);
        } catch (ToolRefused) {
            return [...$mark, 'threadId' => null, 'headline' => null];
        }

        return $mark;
    }

    /**
     * @param  array{id: int, state: string, headline: ?string, at: string, threadId: ?string}  $mark
     */
    public static function runText(array $mark): string
    {
        return $mark['state'] . ($mark['headline'] !== null ? ', ' . preg_replace('/\s+/', ' ', trim($mark['headline'])) : '') . ($mark['threadId'] !== null ? ", thread {$mark['threadId']}" : '');
    }
}
