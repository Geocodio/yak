<?php

use App\Mcp\YakToolCatalog;
use App\Models\AutomationRun;
use App\Models\Thread;

/**
 * @param  array<string, mixed>  $schema
 * @return array<string, mixed>
 */
function normalizedSchema(array $schema): array
{
    unset($schema['$schema']);

    if (($schema['additionalProperties'] ?? null) === false) {
        unset($schema['additionalProperties']);
    }

    if (isset($schema['required'])) {
        sort($schema['required']);
    }

    foreach ($schema as $key => $value) {
        if (is_array($value)) {
            $schema[$key] = normalizedSchema($value);
        }
    }

    ksort($schema);

    return $schema;
}

it('keeps the name, description, schema and early loading of every tool in the catalog', function () {
    $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/mcp/tool-schemas.json')), true);
    $tools = array_map(fn (string $class) => app($class), YakToolCatalog::all());

    expect(array_keys($fixture))->toEqualCanonicalizing(array_map(fn ($tool): string => $tool->name(), $tools));

    foreach ($tools as $tool) {
        $definition = json_decode(json_encode($tool->toArray()), true);

        expect($definition['description'])->toBe($fixture[$tool->name()]['description'], $tool->name());
        expect(normalizedSchema($definition['inputSchema']))->toEqual(normalizedSchema($fixture[$tool->name()]['inputSchema']), $tool->name());
        expect($tool->loadedAtStart())->toBe($fixture[$tool->name()]['alwaysLoad'], $tool->name());
    }
});

it('hides exactly these tools from each kind of thread', function () {
    $main = Thread::factory()->create();

    expect(YakToolCatalog::hiddenFor($main))->toBe(['finish_run', 'request_details', 'start_thread', 'schedule_follow_up', 'record_reading', 'suggest_change', 'automation_inventory'], 'main thread');

    $run = Thread::factory()->create(['automation_run_id' => AutomationRun::factory()->create()->id]);

    expect(YakToolCatalog::hiddenFor($run))->toBe(['request_details', 'automation_inventory'], 'automation run');

    $child = Thread::factory()->create(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id]);

    expect(YakToolCatalog::hiddenFor($child))->toBe(['spawn_thread', 'propose_plan', 'set_checklist', 'set_remaining_work', 'report_joint_test', 'finish_run', 'request_details', 'start_thread', 'schedule_follow_up', 'record_reading', 'suggest_change', 'automation_inventory', 'create_thread', 'assign_thread_owner'], 'sub-thread');

    Thread::query()->whereKey($main->id)->update(['has_public_repo_limits' => true]);

    expect(YakToolCatalog::hiddenFor($main->refresh()))->toBe(['finish_run', 'add_repository', 'propose_automation', 'thread_status', 'thread_pull_request', 'list_decisions', 'answer_question', 'approve_plan', 'interrupt_thread', 'close_thread', 'answer_decision', 'request_access', 'request_review', 'fix_ci', 'request_preview', 'list_automations', 'automation_runs', 'run_automation', 'wait_for_thread', 'send_api_request', 'link_linear_issue', 'start_thread', 'schedule_follow_up', 'record_reading', 'suggest_change', 'automation_inventory'], 'limited thread');
});
