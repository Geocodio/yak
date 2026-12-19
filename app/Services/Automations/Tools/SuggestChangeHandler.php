<?php

namespace App\Services\Automations\Tools;

use App\DataTransferObjects\YakToolResult;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\AutomationSuggestions;
use App\Support\SecretRedactor;
use Illuminate\Support\Str;
use JsonException;

/**
 * Serves `suggest_change`: the run proposes a change to its own card. Nothing changes until a person accepts it.
 *
 * Owner: ledger
 */
class SuggestChangeHandler
{
    public function __construct(private readonly AutomationSuggestions $suggestions, private readonly AutomationNotice $notice) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Thread $thread, array $input): YakToolResult
    {
        $root = $thread->rootThread();
        $run = $root->automation_run_id === null ? null : AutomationRun::query()->with('automation')->find($root->automation_run_id);

        if ($run === null) {
            return new YakToolResult(true, 'This thread is not a run of an automation, so there is nothing to suggest a change to.');
        }

        $setting = trim((string) ($input['setting'] ?? ''));
        $why = trim((string) ($input['why'] ?? ''));

        if ($setting === '' || $why === '') {
            return new YakToolResult(true, 'Give the setting and the reason.');
        }

        try {
            $to = json_decode((string) ($input['to'] ?? ''), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new YakToolResult(true, '`to` must be valid JSON, for example 6 or "by_itself" or ["acme/widgets"].');
        }

        $checked = $this->suggestions->normalize($setting, $to);

        if ($checked['refusal'] !== null) {
            return new YakToolResult(true, $checked['refusal']);
        }

        $automation = $run->automation;
        $blocked = $this->suggestions->blocked($automation, $setting);

        if ($blocked !== null) {
            return new YakToolResult(true, $blocked);
        }

        if ($checked['value'] === $this->suggestions->current($automation, $setting)) {
            return new YakToolResult(true, "{$setting} is already set to that.");
        }

        $evidence = isset($input['evidence']) ? trim((string) $input['evidence']) : '';
        $suggestion = $this->suggestions->make($run, $setting, $checked['value'], SecretRedactor::redact(Str::limit($why, 1000, '')), $evidence === '' ? null : SecretRedactor::redact(Str::limit($evidence, 2000, '')));
        $this->notice->suggestion($automation, $suggestion, $root);

        return new YakToolResult(false, 'The suggestion is saved. A person accepts or dismisses it; nothing changes before that. Go on with your work.');
    }
}
