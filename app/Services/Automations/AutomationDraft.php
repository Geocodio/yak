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
     * @param  array{repository?: ?string, claude_account_id?: ?int, model?: ?string, effort?: ?string}  $picked  what the person chose next to the sentence; it wins over what the agent reads
     */
    public function fromText(User $user, string $text, array $picked = []): Automation
    {
        $text = trim($text);
        $read = $this->read($text);

        return Automation::query()->create([
            'name' => Str::limit((string) ($read['name'] ?? ''), 120, ''),
            'prompt' => (string) (($read['prompt'] ?? '') ?: $text),
            'trigger' => AutomationTrigger::tryFrom((string) ($read['trigger'] ?? '')) ?? AutomationTrigger::Time,
            'schedule' => $this->schedule($read['schedule'] ?? null),
            'timezone' => $this->timezone($read['timezone'] ?? null),
            'repository' => $picked['repository'] ?? (is_string($read['repository'] ?? null) && $read['repository'] !== '' ? $read['repository'] : null),
            'claude_account_id' => $picked['claude_account_id'] ?? null,
            'model' => $picked['model'] ?? null,
            'effort' => $picked['effort'] ?? null,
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

    /**
     * @return array{every: string, at: string, dayOfWeek?: int, dayOfMonth?: int}
     */
    private function schedule(mixed $schedule): array
    {
        $schedule = is_array($schedule) ? $schedule : [];
        $every = in_array($schedule['every'] ?? null, ['hour', 'day', 'weekday', 'week', 'month'], true) ? $schedule['every'] : 'day';
        $at = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($schedule['at'] ?? '')) === 1 ? $schedule['at'] : '09:00';
        $result = ['every' => $every, 'at' => $at];

        if ($every === 'week') {
            $result['dayOfWeek'] = min(7, max(1, (int) ($schedule['dayOfWeek'] ?? 1)));
        }

        if ($every === 'month') {
            $result['dayOfMonth'] = min(28, max(1, (int) ($schedule['dayOfMonth'] ?? 1)));
        }

        return $result;
    }

    private function timezone(mixed $timezone): string
    {
        return is_string($timezone) && in_array($timezone, timezone_identifiers_list(), true) ? $timezone : (string) config('app.timezone', 'UTC');
    }
}
