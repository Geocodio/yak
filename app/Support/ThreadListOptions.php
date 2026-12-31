<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * What the sidebar thread list can be arranged and narrowed by, for the account's own arrangement and for saved views.
 */
final class ThreadListOptions
{
    /** The first level also takes `none`; a second level is one of the others. */
    public const array GROUPINGS = ['state', 'date', 'repo', 'source', 'starter', 'project', 'none'];

    public const array ORDERS = ['newest', 'activity', 'title'];

    public const array DETAILS = ['source', 'status', 'repo', 'pull_request', 'starter', 'time'];

    /**
     * The rules of the arrangement keys, under a prefix such as `options.`.
     *
     * @return array<string, list<mixed>>
     */
    public static function arrangementRules(string $prefix = ''): array
    {
        return [
            "{$prefix}subgroup" => ['sometimes', 'nullable', Rule::in(array_diff(self::GROUPINGS, ['none']))],
            "{$prefix}order" => ['sometimes', Rule::in(self::ORDERS)],
            "{$prefix}details" => ['sometimes', 'array'],
            "{$prefix}details.*" => [Rule::in(self::DETAILS)],
        ];
    }

    /**
     * The rules of the filters the page applies by itself, in the `options` of a saved view.
     *
     * @return array<string, list<mixed>>
     */
    public static function filterRules(): array
    {
        return [
            'options.states' => ['sometimes', 'array', 'max:20'],
            'options.states.*' => ['string', 'max:32'],
            'options.pullRequests' => ['sometimes', 'array', 'max:20'],
            'options.pullRequests.*' => ['string', 'max:32'],
            'options.days' => ['sometimes', 'array', 'max:3'],
            'options.days.*' => ['string', 'max:32'],
            'options.isUnread' => ['sometimes', 'boolean'],
        ];
    }
}
