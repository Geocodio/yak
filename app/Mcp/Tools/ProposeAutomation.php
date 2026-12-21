<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('propose_automation')]
#[Description('Draft an automation: work that Yak does again at a time, on a call from another tool, or when a check of a connection looks wrong. Use it when the person asks to keep an eye on something or to repeat a task. Nothing runs yet: the conversation shows a card, and a person turns it on there. When you set up an automation from a problem, also give the optional fields (repos, steps, outcomes, write_tools_wanted, guardrails, memory, evidence and a reason for each) from what automation_inventory lists. Give schedule for time, and check for check. A check calls one read-only tool of a connection, reads one number from its answer at path, and compares it. tell lists the people to tell (email or name); without it only the person who turns it on is told. Call it again with the same name and every field to change a draft that is not turned on yet; only a person changes one that is on, on the Automations page.')]
class ProposeAutomation extends ThreadOnlyTool
{
    /**
     * The arguments of a check are free-form, which the fluent schema cannot say, so that one property is written out.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $definition = parent::toArray();
        $definition['inputSchema']['properties']['check']['properties']['arguments'] = ['default' => (object) [], 'type' => 'object', 'propertyNames' => ['type' => 'string'], 'additionalProperties' => (object) []];

        return $definition;
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
            'what' => $schema->string()->required(),
            'trigger' => $schema->string()->enum(['time', 'call', 'check'])->required(),
            'schedule' => $schema->object([
                'every' => $schema->string()->enum(['hour', 'day', 'weekday', 'week', 'month'])->required(),
                'at' => $schema->string()->pattern('^([01]\\d|2[0-3]):[0-5]\\d$')->default('09:00'),
                'days_of_week' => $schema->array()->items($schema->integer()->min(1)->max(7))->min(1)->description('For every week: the days, Monday is 1.'),
                'day_of_month' => $schema->integer()->min(1)->max(28),
            ]),
            'timezone' => $schema->string()->description('An IANA time zone, only when the person named one. Without it the time is in their local time.'),
            'check' => $schema->object([
                'connection' => $schema->string()->required(),
                'tool' => $schema->string()->required(),
                'arguments' => $schema->object()->default([]),
                'path' => $schema->string()->required(),
                'every_minutes' => $schema->integer()->min(15)->max(1440)->default(60),
                'rule' => $schema->object([
                    'kind' => $schema->string()->enum(['above', 'below', 'change'])->required(),
                    'value' => $schema->number()->required(),
                ])->required(),
            ]),
            'repo' => $schema->string(),
            'tell' => $schema->array()->items($schema->string()),
            'trigger_reason' => $schema->string()->description('One sentence: why this trigger.'),
            'schedule_reason' => $schema->string()->description('One sentence: why this rhythm.'),
            'tell_reason' => $schema->string()->description('One sentence: why these people.'),
            'repos' => $schema->object([
                'mode' => $schema->string()->enum(['one', 'list', 'all'])->required(),
                'slugs' => $schema->array()->items($schema->string())->description('Repositories from automation_inventory. Not used for all, which only an admin may propose.'),
                'reason' => $schema->string(),
            ])->description('The repositories it works in. The fewest that do the job.'),
            'steps' => $schema->array()->items($schema->object([
                'step' => $schema->string()->required(),
                'settings' => $schema->object()->default([]),
                'reason' => $schema->string(),
            ]))->description('Steps that Yak runs as code before the agent, in order.'),
            'outcomes' => $schema->array()->items($schema->object([
                'level' => $schema->string()->enum(['always', 'inside_yak', 'team_tools', 'outside'])->required(),
                'kind' => $schema->string()->enum(config('automations.outcome_kinds'))->required(),
                'mode' => $schema->string()->enum(['by_itself', 'draft', 'never'])->required(),
                'reason' => $schema->string()->description('Required above the level always.'),
            ]))->description('What a run may do, by level.'),
            'write_tools_wanted' => $schema->array()->items($schema->object([
                'name' => $schema->string()->required()->description('As listed by automation_inventory, such as github.create_issue.'),
                'reason' => $schema->string()->required(),
            ]))->description('Write tools you ask for. This never grants them: a person ticks them on the card.'),
            'guardrails' => $schema->object([
                'runs_per_day' => $schema->integer()->min(1),
                'threads_per_run' => $schema->integer()->min(1),
                'open_at_once' => $schema->integer()->min(1),
                'merge_rate_closed' => $schema->integer()->min(1),
                'merge_rate_window' => $schema->integer()->min(1),
                'same_work_days' => $schema->integer()->min(1),
                'failure_pause' => $schema->integer()->min(1),
                'attention_days' => $schema->integer()->min(1),
                'event_batch' => $schema->string()->enum(['each', 'hour', 'day']),
                'start_mode' => $schema->string()->enum(['by_itself', 'draft', 'never']),
                'reason' => $schema->string(),
            ])->description('Limits at or below the team defaults. Values above a ceiling are cut.'),
            'memory' => $schema->object([
                'text' => $schema->string()->required()->description('Up to 8,000 characters, only facts you checked in this run, with the date of any number.'),
                'reason' => $schema->string(),
            ])->description('Starting memory, kept for each repository.'),
            'evidence' => $schema->array()->items($schema->object([
                'ref' => $schema->string()->required()->description('A file, workflow or URL you read.'),
                'line' => $schema->string()->required()->description('What it showed, in one line.'),
            ]))->description('What you read to decide this.'),
        ];
    }
}
