<?php

namespace App\Http\Requests\Automations;

use App\Enums\AutomationEventKind;
use App\Enums\AutomationTrigger;
use App\Enums\RepositoryMode;
use App\Enums\StartMode;
use App\Models\Automation;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationSchedule;
use App\Services\Automations\Guardrails;
use App\Services\Automations\Steps\AutomationSteps;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The fields of the card of an automation, as the board sends them, for the requests that make or change one.
 */
trait ValidatesAutomationCard
{
    /** The snake case names of the contract, for the five that the page sends in camel case. */
    private const array ALIASES = ['claude_account_id' => 'claudeAccountId', 'is_private' => 'isPrivate', 'tell_user_ids' => 'tellUserIds', 'allowed_writes' => 'allowedWrites', 'daily_limit' => 'dailyLimit'];

    protected function prepareForValidation(): void
    {
        foreach (self::ALIASES as $snake => $camel) {
            if ($this->has($snake) && ! $this->has($camel)) {
                $this->merge([$camel => $this->input($snake)]);
            }
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function cardRules(): array
    {
        $slugs = Rule::exists('repositories', 'slug')->where('is_active', true)->where('is_workspace', false);

        return [
            'name' => ['sometimes', 'string', 'max:120'],
            'prompt' => ['sometimes', 'string', 'max:20000'],
            'trigger' => ['sometimes', Rule::enum(AutomationTrigger::class)],
            'schedule' => ['sometimes', 'nullable', 'array'],
            'schedule.every' => ['required_with:schedule', Rule::in(['hour', 'day', 'weekday', 'week', 'month'])],
            'schedule.at' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'schedule.daysOfWeek' => ['nullable', 'array', 'max:7'],
            'schedule.daysOfWeek.*' => ['integer', 'between:1,7'],
            'schedule.dayOfMonth' => ['nullable', 'integer', 'between:1,28'],
            'timezone' => ['sometimes', 'nullable', Rule::in(AutomationSchedule::timezones())],
            'check' => ['sometimes', 'nullable', 'array'],
            'check.connectionId' => ['required_with:check', 'integer'],
            'check.tool' => ['required_with:check', 'string', 'max:200'],
            'check.arguments' => ['nullable', 'array'],
            'check.path' => ['required_with:check', 'string', 'max:200'],
            'check.everyMinutes' => ['required_with:check', 'integer', 'between:15,1440'],
            'check.rule.kind' => ['required_with:check', Rule::in(['above', 'below', 'change'])],
            'check.rule.value' => ['required_with:check', 'numeric'],
            'check.rule.window' => ['nullable', 'integer', 'between:1,50'],
            'event_trigger' => ['sometimes', 'nullable', 'array'],
            'event_trigger.kinds' => ['required_with:event_trigger', 'array', 'min:1', 'max:30'],
            'event_trigger.kinds.*' => ['string', Rule::enum(AutomationEventKind::class)],
            'event_trigger.batch' => ['nullable', Rule::in(Guardrails::EVENT_BATCHES)],
            'event_trigger.filters' => ['nullable', 'array:labels,paths,authors,jobs'],
            'event_trigger.filters.*' => ['array', 'max:20'],
            'event_trigger.filters.*.*' => ['string', 'max:200'],
            'repository' => ['sometimes', 'nullable', 'string', Rule::exists('repositories', 'slug')->where('is_active', true)],
            'repository_mode' => ['sometimes', Rule::enum(RepositoryMode::class)],
            'repositories' => ['sometimes', 'nullable', 'array', 'max:200'],
            'repositories.*' => ['string', $slugs],
            'repository_notes' => ['sometimes', 'nullable', 'array', 'max:200'],
            'repository_notes.*' => ['nullable', 'string', 'max:2000'],
            'guardrails' => ['sometimes', 'nullable', 'array'],
            'guardrails.*' => ['nullable'],
            'guardrails.repositories' => ['sometimes', 'nullable', 'array', 'max:200'],
            'guardrails.repositories.*' => ['array'],
            'start_mode' => ['sometimes', Rule::enum(StartMode::class)],
            'outcomes' => ['sometimes', 'nullable', 'array'],
            'outcomes.*' => [Rule::enum(StartMode::class)],
            'steps' => ['sometimes', 'nullable', 'array', 'max:20'],
            'steps.*.step' => ['required', 'string', Rule::in(AutomationSteps::names())],
            'steps.*.settings' => ['nullable', 'array'],
            'claudeAccountId' => ['sometimes', 'nullable', 'integer', 'exists:claude_accounts,id'],
            'isPrivate' => ['sometimes', 'boolean'],
            'model' => ['sometimes', 'nullable', 'string', 'max:100'],
            'effort' => ['sometimes', 'nullable', 'string', 'max:20'],
            'tellUserIds' => ['sometimes', 'array', 'max:50'],
            'tellUserIds.*' => ['integer', 'exists:users,id'],
            'allowedWrites' => ['sometimes', 'array', 'max:50'],
            'allowedWrites.*' => ['string', 'max:300'],
            'dailyLimit' => ['sometimes', 'integer', 'between:1,' . (app(Guardrails::class)->ceilings()['runs_per_day'] ?? 48)],
        ];
    }

    /**
     * What the rules cannot say: only admins pick all repositories, notes and outcomes name what exists, and a list names at least one.
     *
     * @return Closure(Validator): void
     */
    protected function cardChecks(): Closure
    {
        return function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $user = $this->user();
            $mode = $this->input('repository_mode');

            if ($mode === RepositoryMode::All->value && ! ($user instanceof User && $user->isAdmin())) {
                $validator->errors()->add('repository_mode', 'Only an admin can pick all repositories.');
            }

            // The board sends only what changed, so the mode and the list it keeps count as well as the ones sent.
            $stored = $this->route('automation');
            $stored = $stored instanceof Automation ? $stored : null;
            $mode ??= $stored?->repository_mode->value;
            $repositories = $this->has('repositories') ? (array) $this->input('repositories', []) : ($stored->repositories ?? []);

            $ownLimits = array_keys((array) $this->input('guardrails.repositories', []));
            $listed = $mode === RepositoryMode::List->value ? $repositories : null;
            $known = Repository::query()->whereIn('slug', $ownLimits)->pluck('slug')->all();

            foreach ($ownLimits as $slug) {
                if (! in_array($slug, $known, true) || ($listed !== null && ! in_array($slug, $listed, true))) {
                    $validator->errors()->add('guardrails.repositories', "A limit names {$slug}, which this automation does not run in.");
                }
            }

            if ($mode === RepositoryMode::List->value && ($this->has('repositories') || $this->has('repository_mode')) && $repositories === []) {
                $validator->errors()->add('repositories', 'Pick at least one repository.');
            }

            // A repository that the editor cannot open on GitHub fails like one that does not exist.
            $access = app(AutomationAccess::class);
            $named = ['repository' => [$this->input('repository')], 'repositories' => (array) $this->input('repositories', []), 'repository_notes' => array_keys((array) $this->input('repository_notes')), 'guardrails.repositories' => $ownLimits];

            foreach ($named as $field => $slugs) {
                foreach ($slugs as $slug) {
                    if (is_string($slug) && $user instanceof User && ! $access->mayOpenRepository($user, $slug)) {
                        $validator->errors()->add($field, "The selected {$field} is invalid.");
                    }
                }
            }

            $unknownNotes = array_diff(array_keys((array) $this->input('repository_notes')), Repository::query()->where('is_active', true)->pluck('slug')->all());
            $unknownNotes === [] || $validator->errors()->add('repository_notes', 'A note belongs to a repository that exists.');

            // A built-in job starts its work from its own engine, which never runs the steps of the card.
            $scripts = array_column(array_filter((array) $this->input('steps', []), fn (mixed $step): bool => is_array($step) && ($step['step'] ?? null) === 'script'), 'settings');

            if ($scripts !== [] && $stored?->built_in !== null) {
                $validator->errors()->add('steps', 'A built-in automation cannot run a script.');
            }

            // A rule on one key of the settings would make the validated settings keep that key alone, so the script is checked here.
            foreach ($scripts as $settings) {
                $script = is_array($settings) ? ($settings['script'] ?? '') : '';
                is_string($script) && mb_strlen($script) <= 20000 || $validator->errors()->add('steps', 'A script is text of up to 20,000 characters.');
            }

            $unknownKinds = array_diff(array_keys((array) $this->input('outcomes')), config('automations.outcome_kinds'));
            $unknownKinds === [] || $validator->errors()->add('outcomes', 'Unknown kind of work: ' . implode(', ', $unknownKinds) . '.');
        };
    }

    /**
     * The validated fields as columns of the automation. Guardrails are clamped when they are saved.
     *
     * @return array<string, mixed>
     */
    public function columns(): array
    {
        $columns = [];

        foreach ($this->validated() as $key => $value) {
            $columns[array_flip(self::ALIASES)[$key] ?? $key] = $key === 'schedule' && $value !== null ? AutomationSchedule::normalize($value) : $value;
        }

        return $columns;
    }
}
