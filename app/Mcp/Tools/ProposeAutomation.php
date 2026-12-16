<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('propose_automation')]
#[Description('Draft an automation: work that Yak does again at a time, on a call from another tool, or when a check of a connection looks wrong. Use it when the person asks to keep an eye on something or to repeat a task. Nothing runs yet: the conversation shows a card, and a person turns it on there. Give schedule for time, and check for check. A check calls one read-only tool of a connection, reads one number from its answer at path, and compares it. tell lists the people to tell (email or name); without it only the person who turns it on is told. Call it again with the same name and every field to change a draft that is not turned on yet; only a person changes one that is on, on the Automations page.')]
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
        ];
    }
}
