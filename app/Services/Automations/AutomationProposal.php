<?php

namespace App\Services\Automations;

use App\Enums\RepositoryMode;
use App\Enums\StartMode;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Arr;

/**
 * Checks the optional fields of `propose_automation` v2 against what the person may use, and turns them into the
 * `automations.proposal` shape: `{field: {value, reason}}`. Owner: setup.
 *
 * @phpstan-type Proposal array<string, array{value: mixed, reason: string|null}>
 */
class AutomationProposal
{
    public const int MEMORY_LIMIT = 8000;

    public const int REASON_LIMIT = 300;

    public const array LEVELS = ['always', 'inside_yak', 'team_tools', 'outside'];

    private const int MAX_STEPS = 12;

    public function __construct(private readonly AutomationInventory $inventory, private readonly Guardrails $guardrails) {}

    /**
     * @param  array<string, mixed>  $input  the arguments of the tool; every v2 field is optional
     * @param  Thread|null  $thread  the conversation that proposes it
     * @return array{proposal: Proposal, notes: list<string>}|string a sentence for the agent when something is refused
     */
    public function validate(User $person, array $input, bool $fresh = false, ?Thread $thread = null): array|string
    {
        $inventory = $this->inventory->for($person, $fresh, $thread);
        $proposal = [];
        $notes = [];

        foreach (['trigger', 'schedule', 'tell'] as $field) {
            if (isset($input["{$field}_reason"])) {
                $proposal[$field] = ['value' => null, 'reason' => $this->reason($input["{$field}_reason"])];
            }
        }

        if (isset($input['repos'])) {
            $repos = $this->repos($inventory, $input['repos']);

            if (is_string($repos)) {
                return $repos;
            }

            $proposal['repos'] = $repos;
        }

        foreach (['steps', 'outcomes', 'write_tools_wanted'] as $field) {
            if (isset($input[$field])) {
                $checked = match ($field) {
                    'steps' => $this->steps($input[$field]),
                    'outcomes' => $this->outcomes($input[$field]),
                    default => $this->writeToolsWanted($this->inventory->writeToolNames($inventory), $input[$field]),
                };

                if (is_string($checked)) {
                    return $checked;
                }

                $proposal[$field] = ['value' => $checked, 'reason' => null];
            }
        }

        if (isset($input['guardrails'])) {
            $guardrails = $this->guardrailsOf($input['guardrails'], $notes);

            if (is_string($guardrails)) {
                return $guardrails;
            }

            $proposal['guardrails'] = $guardrails;
        }

        if (isset($input['memory'])) {
            $memory = is_array($input['memory']) ? $input['memory'] : [];
            $text = trim((string) ($memory['text'] ?? ''));

            if (mb_strlen($text) > self::MEMORY_LIMIT) {
                return 'The starting memory is ' . mb_strlen($text) . ' characters. The limit is ' . self::MEMORY_LIMIT . '. Keep only what a later run would otherwise rediscover.';
            }

            if ($text !== '') {
                if (($proposal['repos']['value']['slugs'] ?? []) === [] && ($proposal['repos']['value']['mode'] ?? null) !== 'all' && ! isset($input['repo'])) {
                    return 'Memory is kept for each repository. Name the repositories in repos (or repo) first.';
                }

                $proposal['memory'] = ['value' => $text, 'reason' => $this->reason($memory['reason'] ?? null)];
            }
        }

        if (isset($input['evidence'])) {
            $proposal['evidence'] = ['value' => $this->evidence($input['evidence']), 'reason' => null];
        }

        return ['proposal' => $proposal, 'notes' => $notes];
    }

    /**
     * The tool arguments that a stored proposal came from, so Turn on can check it again.
     *
     * @param  Proposal  $proposal
     * @param  string|null  $repository  the one repository the draft was proposed for, which the proposal itself does not keep
     * @return array<string, mixed>
     */
    public function inputFrom(array $proposal, ?string $repository = null): array
    {
        $input = $repository === null ? [] : ['repo' => $repository];

        foreach (['trigger', 'schedule', 'tell'] as $field) {
            if (isset($proposal[$field])) {
                $input["{$field}_reason"] = $proposal[$field]['reason'];
            }
        }

        foreach (['steps', 'outcomes', 'write_tools_wanted', 'evidence'] as $field) {
            if (isset($proposal[$field])) {
                $input[$field] = $proposal[$field]['value'];
            }
        }

        foreach (['repos', 'guardrails'] as $field) {
            if (isset($proposal[$field])) {
                $input[$field] = [...(array) $proposal[$field]['value'], 'reason' => $proposal[$field]['reason']];
            }
        }

        if (isset($proposal['memory'])) {
            $input['memory'] = ['text' => $proposal['memory']['value'], 'reason' => $proposal['memory']['reason']];
        }

        return $input;
    }

    /**
     * What a person reads on the card as the reasons, as the note of the first version.
     *
     * @param  Proposal  $proposal
     */
    public function note(array $proposal): ?string
    {
        $lines = [];

        foreach ($proposal as $field => $entry) {
            if ($entry['reason'] !== null && $entry['reason'] !== '') {
                $lines[] = str_replace('_', ' ', ucfirst($field)) . ': ' . $entry['reason'];
            }

            foreach (in_array($field, ['steps', 'outcomes', 'write_tools_wanted'], true) ? (array) $entry['value'] : [] as $item) {
                if (is_array($item) && ($item['reason'] ?? '') !== '') {
                    $lines[] = ucfirst(str_replace('_', ' ', $field)) . ' ' . ($item['step'] ?? $item['kind'] ?? $item['name'] ?? '') . ': ' . $item['reason'];
                }
            }
        }

        return $lines === [] ? null : mb_substr(implode("\n", $lines), 0, 4000);
    }

    /**
     * @param  array{repositories: array<int, array{slug: string}>, is_admin: bool}  $inventory
     * @return array{value: array{mode: string, slugs: list<string>}, reason: string|null}|string
     */
    private function repos(array $inventory, mixed $input): array|string
    {
        $input = is_array($input) ? $input : [];
        $mode = RepositoryMode::tryFrom((string) ($input['mode'] ?? ''));

        if ($mode === null) {
            return 'repos needs a mode of one, list or all.';
        }

        $visible = array_column($inventory['repositories'], 'slug');
        $slugs = array_values(array_unique(array_map(strval(...), array_filter((array) ($input['slugs'] ?? []), is_string(...)))));

        if ($mode === RepositoryMode::All) {
            return $inventory['is_admin']
                ? ['value' => ['mode' => 'all', 'slugs' => []], 'reason' => $this->reason($input['reason'] ?? null)]
                : 'Only an admin may propose every repository. Name the ones this needs in a list.';
        }

        $unknown = array_values(array_diff($slugs, $visible));

        if ($slugs === [] || $unknown !== []) {
            return ($unknown === [] ? 'Name at least one repository.' : implode(', ', $unknown) . ' is not an active repository you may use.') . ' The ones you may name are: ' . implode(', ', $visible) . '.';
        }

        if ($mode === RepositoryMode::One && count($slugs) > 1) {
            return 'A mode of one names one repository. Use list for several.';
        }

        return ['value' => ['mode' => $mode->value, 'slugs' => $slugs], 'reason' => $this->reason($input['reason'] ?? null)];
    }

    /**
     * @return list<array{step: string, settings: array<string, mixed>, reason: string|null}>|string
     */
    private function steps(mixed $input): array|string
    {
        $steps = [];

        foreach (array_slice(is_array($input) ? array_values($input) : [], 0, self::MAX_STEPS) as $entry) {
            $name = is_array($entry) ? trim((string) ($entry['step'] ?? '')) : '';

            if ($name === '' || mb_strlen($name) > 60) {
                return 'Every step needs a name of up to 60 characters.';
            }

            // A script runs as code in a sandbox, so only a person who may edit the card writes one, on the board.
            if ($name === 'script') {
                return 'A script step is written by a person on the board. Propose the other steps.';
            }

            $steps[] = ['step' => $name, 'settings' => is_array($entry['settings'] ?? null) ? $entry['settings'] : [], 'reason' => $this->reason($entry['reason'] ?? null)];
        }

        return $steps;
    }

    /**
     * @return list<array{level: string, kind: string, mode: string, reason: string|null}>|string
     */
    private function outcomes(mixed $input): array|string
    {
        $outcomes = [];

        foreach (is_array($input) ? $input : [] as $entry) {
            $entry = is_array($entry) ? $entry : [];
            $level = (string) ($entry['level'] ?? '');
            $kind = trim((string) ($entry['kind'] ?? ''));
            $mode = StartMode::tryFrom((string) ($entry['mode'] ?? ''));
            $reason = $this->reason($entry['reason'] ?? null);

            if (! in_array($level, self::LEVELS, true) || $kind === '' || mb_strlen($kind) > 60 || $mode === null) {
                return 'Every outcome needs a level of ' . implode(', ', self::LEVELS) . ', a kind and a mode of by_itself, draft or never.';
            }

            if (! in_array($kind, config('automations.outcome_kinds'), true)) {
                return "The kind {$kind} is not one Yak knows. Use one of: " . implode(', ', config('automations.outcome_kinds')) . '.';
            }

            if ($level !== 'always' && $reason === null) {
                return "The outcome {$kind} is at the level {$level}, so it needs a reason a person can judge.";
            }

            $outcomes[] = ['level' => $level, 'kind' => $kind, 'mode' => $mode->value, 'reason' => $reason];
        }

        return $outcomes;
    }

    /**
     * Write tools are named, never granted: a person ticks them on the card.
     *
     * @param  list<string>  $allowed  names such as `github.create_issue`
     * @return list<array{name: string, reason: string|null}>|string
     */
    private function writeToolsWanted(array $allowed, mixed $input): array|string
    {
        $wanted = [];

        foreach (is_array($input) ? $input : [] as $entry) {
            $name = is_array($entry) ? (string) ($entry['name'] ?? '') : '';
            $reason = is_array($entry) ? $this->reason($entry['reason'] ?? null) : null;

            if (! in_array($name, $allowed, true)) {
                return "{$name} is not a write tool that this person may use. " . ($allowed === [] ? 'There are none.' : 'They are: ' . implode(', ', $allowed) . '.');
            }

            if ($reason === null) {
                return "Say in a reason why {$name} is needed. It is only a request: a person decides whether to allow it.";
            }

            $wanted[] = ['name' => $name, 'reason' => $reason];
        }

        return $wanted;
    }

    /**
     * @param  list<string>  $notes  gets a sentence for every value that was cut to a ceiling
     * @return array{value: array<string, int|string>, reason: string|null}|string
     */
    private function guardrailsOf(mixed $input, array &$notes): array|string
    {
        $input = is_array($input) ? $input : [];
        $values = Arr::only($input, array_keys(Guardrails::DEFAULTS));
        $clamped = $this->guardrails->clamp($values);

        foreach ($clamped as $key => $value) {
            if ((string) $value !== (string) $values[$key]) {
                $notes[] = "{$key} was cut from {$values[$key]} to {$value}, the limit of the team.";
            }
        }

        if (isset($input['start_mode'])) {
            $mode = StartMode::tryFrom((string) $input['start_mode']);

            if ($mode === null) {
                return 'start_mode is by_itself, draft or never.';
            }

            $clamped['start_mode'] = $mode->value;
        }

        return ['value' => $clamped, 'reason' => $this->reason($input['reason'] ?? null)];
    }

    /**
     * @return list<array{ref: string, line: string}>
     */
    private function evidence(mixed $input): array
    {
        $evidence = [];

        foreach (array_slice(is_array($input) ? array_values($input) : [], 0, 20) as $entry) {
            if (is_array($entry) && trim((string) ($entry['ref'] ?? '')) !== '') {
                $evidence[] = ['ref' => mb_substr(trim((string) $entry['ref']), 0, 300), 'line' => mb_substr(trim((string) ($entry['line'] ?? '')), 0, 300)];
            }
        }

        return $evidence;
    }

    private function reason(mixed $reason): ?string
    {
        $reason = is_string($reason) ? trim($reason) : '';

        return $reason === '' ? null : mb_substr($reason, 0, self::REASON_LIMIT);
    }
}
