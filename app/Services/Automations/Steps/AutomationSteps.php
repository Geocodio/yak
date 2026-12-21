<?php

namespace App\Services\Automations\Steps;

use InvalidArgumentException;

/**
 * The library of code steps. The card of an automation lists steps by these names, in the order they run.
 */
final class AutomationSteps
{
    /**
     * @var array<string, class-string<CodeStep>>
     */
    private const array STEPS = [
        'ci_timing' => CiTimingStep::class,
        'flaky_tests' => FlakyTestStep::class,
        'sentry_issues' => SentryIssuesStep::class,
        'review_feedback' => ReviewFeedbackStep::class,
        'ci_failures' => CiFailuresStep::class,
        'preview_failed' => PreviewFailedStep::class,
        'connection_check' => ConnectionCheckStep::class,
        'script' => ScriptStep::class,
    ];

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::STEPS);
    }

    public static function exists(string $name): bool
    {
        return isset(self::STEPS[$name]);
    }

    public static function make(string $name): CodeStep
    {
        return isset(self::STEPS[$name]) ? app(self::STEPS[$name]) : throw new InvalidArgumentException("There is no step named {$name}.");
    }

    /**
     * The settings of a step as the card gives them, over the defaults of the step.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    public static function settingsFor(string $name, array $given): array
    {
        return [...self::make($name)->defaults(), ...$given];
    }
}
