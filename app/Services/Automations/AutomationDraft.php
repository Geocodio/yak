<?php

namespace App\Services\Automations;

use App\Ai\Agents\AutomationDraftAgent;
use App\Enums\AutomationTrigger;
use App\Models\Automation;
use App\Models\User;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns a sentence into a draft automation. Nothing runs until a person turns it on.
 */
class AutomationDraft
{
    /**
     * A sentence that the agent cannot read still gives a draft: the sentence becomes its prompt and the form opens empty.
     *
     * @param  array{repository?: ?string, claude_account_id?: ?int, model?: ?string, effort?: ?string, is_private?: bool, timezone?: ?string}  $picked  what the person chose next to the sentence; it wins over what the agent reads, except that a time zone in the sentence wins over the one of their browser
     */
    public function fromText(User $user, string $text, array $picked = []): Automation
    {
        $text = trim($text);
        $read = $this->read($text);
        $schedule = AutomationSchedule::normalize($read['schedule'] ?? null);

        return Automation::query()->create([
            'name' => Str::limit((string) ($read['name'] ?? ''), 120, ''),
            'prompt' => (string) (($read['prompt'] ?? '') ?: $text),
            'trigger' => AutomationTrigger::tryFrom((string) ($read['trigger'] ?? '')) ?? AutomationTrigger::Time,
            'schedule' => $schedule,
            'daily_limit' => AutomationSchedule::dailyLimit($schedule),
            'timezone' => $this->timezone($read['timezone'] ?? null) ?? $this->timezone($picked['timezone'] ?? null) ?? (string) config('app.timezone', 'UTC'),
            'repository' => $picked['repository'] ?? (is_string($read['repository'] ?? null) && $read['repository'] !== '' ? $read['repository'] : null),
            'claude_account_id' => $picked['claude_account_id'] ?? null,
            'model' => $picked['model'] ?? null,
            'effort' => $picked['effort'] ?? null,
            'is_private' => $picked['is_private'] ?? true,
            'tell_user_ids' => [$user->id],
            'allowed_writes' => [],
            'created_by_user_id' => $user->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $text): array
    {
        try {
            $answer = (string) (new AutomationDraftAgent)->prompt($text)->text;
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }

        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');
        $decoded = $start === false || $end === false ? null : json_decode(substr($answer, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function timezone(mixed $timezone): ?string
    {
        return is_string($timezone) && in_array($timezone, AutomationSchedule::timezones(), true) ? $timezone : null;
    }
}
