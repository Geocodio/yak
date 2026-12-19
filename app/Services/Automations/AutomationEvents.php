<?php

namespace App\Services\Automations;

use App\Enums\AutomationEventKind;

/**
 * Takes in the events that automations may wait for. Never calls outside services. Owner: events.
 */
class AutomationEvents
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  string  $dedupeKey  the same event from the same source has the same key
     * @param  int|null  $originAutomationId  the automation whose work caused the event
     */
    public function record(AutomationEventKind $kind, ?string $repository, array $payload, string $dedupeKey, ?int $originAutomationId = null, int $triggerDepth = 0): void {}
}
