<?php

namespace App\Mcp\Tools;

use App\Http\Resources\AutomationRowData;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Automation;
use App\Services\Automations\AutomationAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('automation_runs')]
#[Description('The latest runs of one automation: run id, state, headline and the thread that did the work. Read only. Use the id that list_automations returned.')]
class AutomationRuns extends YakTool
{
    public function __construct(private readonly AutomationAccess $access) {}

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['automation' => $schema->string()->required(), 'limit' => $schema->integer()->min(1)->max(20)];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $person = $caller->requirePerson();
        $reference = $request->get('automation');
        $automation = is_string($reference) ? $this->access->visibleTo(Automation::query(), $person)->where('public_id', $reference)->first() : null;

        if ($automation === null) {
            throw new ToolRefused('No automation with that id. Call list_automations for the ids you may see.');
        }

        if (! $this->access->mayReadDetails($automation, $person)) {
            throw new ToolRefused('That automation is private, so its runs are hidden from you.');
        }

        $limit = is_numeric($request->get('limit')) ? max(1, min(20, (int) $request->get('limit'))) : 10;
        $lines = $automation->runs()->with('thread')->latest('id')->limit($limit)->get()
            ->map(function ($run) use ($person): string {
                $mark = AutomationRowData::mark($run, $person);

                return "Run {$mark['id']}: " . ListAutomations::runText($mark) . " ({$mark['at']})";
            });

        return Response::text($lines->isEmpty() ? 'No runs yet.' : $lines->implode("\n"));
    }
}
