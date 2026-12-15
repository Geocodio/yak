<?php

namespace App\Channels\Sentry;

use Illuminate\Validation\Rule;

/**
 * The validation of the Sentry policy fields, for the global policy (every field set) and for a repository's
 * override (a field may be null, which follows the global value).
 */
final class SentryPolicyRules
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function fields(bool $nullable, string $prefix = ''): array
    {
        $first = $nullable ? ['nullable'] : ['required'];

        return [
            "{$prefix}minimumLevel" => [...$first, Rule::in(SentryPolicy::LEVELS)],
            "{$prefix}eventCount" => [...$first, 'integer', 'min:1', 'max:100000'],
            "{$prefix}window" => [...$first, Rule::in(SentryPolicy::WINDOWS)],
            "{$prefix}dailyLimit" => [...$first, 'integer', 'min:1', 'max:1000'],
            "{$prefix}includeBacklog" => [...$first, 'boolean'],
        ];
    }
}
