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

it('pins every tool of the catalog and no tool that is gone', function () {
    $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/mcp/tool-schemas.json')), true);
    $names = array_map(fn (string $class): string => app($class)->name(), YakToolCatalog::all());

    expect(array_keys($fixture))->toEqualCanonicalizing($names);
});

it('keeps the name, description, schema and early loading of each tool', function () {
    $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/mcp/tool-schemas.json')), true);

    foreach (YakToolCatalog::all() as $class) {
        $tool = app($class);

        expect($fixture)->toHaveKey($tool->name());

        $definition = json_decode(json_encode($tool->toArray()), true);

        expect($definition['description'])->toBe($fixture[$tool->name()]['description'], $tool->name());
        expect(normalizedSchema($definition['inputSchema']))->toEqual(normalizedSchema($fixture[$tool->name()]['inputSchema']), $tool->name());
        expect($tool->loadedAtStart())->toBe($fixture[$tool->name()]['alwaysLoad'], $tool->name());
    }

});

it('hides the same tools as before', function (Closure $makeThread, array $hidden) {
    expect(YakToolCatalog::hiddenFor($makeThread()))->toBe($hidden);
})->with([
    'main thread' => [fn () => Thread::factory()->create(), ['finish_run', 'request_details', 'start_thread', 'schedule_follow_up', 'record_reading', 'suggest_change', 'automation_inventory']],
    'automation run' => [fn () => Thread::factory()->create(['automation_run_id' => AutomationRun::factory()->create()->id]), ['request_details', 'automation_inventory']],
    'sub-thread' => [function () {
        $parent = Thread::factory()->create();

        return Thread::factory()->create(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id]);
    }, ['spawn_thread', 'propose_plan', 'set_checklist', 'report_joint_test', 'finish_run', 'request_details', 'start_thread', 'schedule_follow_up', 'record_reading', 'suggest_change', 'automation_inventory']],
    'limited thread' => [function () {
        $thread = Thread::factory()->create();
        Thread::query()->whereKey($thread->id)->update(['has_public_repo_limits' => true]);

        return $thread->refresh();
    }, ['finish_run', 'add_repository', 'find_threads', 'propose_automation', 'read_thread', 'thread_status', 'thread_pull_request', 'list_decisions', 'answer_question', 'approve_plan', 'interrupt_thread', 'close_thread', 'answer_decision', 'request_access', 'request_review', 'fix_ci', 'request_preview', 'list_automations', 'automation_runs', 'run_automation', 'wait_for_thread', 'send_api_request', 'link_linear_issue', 'start_thread', 'schedule_follow_up', 'record_reading', 'suggest_change', 'automation_inventory', 'review_items', 'mark_review_item', 'queue_review_reply', 'ask_review_questions', 'update_review_questions', 'request_follow_up_review']],
]);
