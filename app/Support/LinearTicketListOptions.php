<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * What the Linear tickets of the start screen can be grouped, sorted and narrowed by. It is kept on the account in
 * {@see ListArrangement}, and resources/js/lib/linearTicketView.ts reads it back.
 */
final class LinearTicketListOptions
{
    public const string LIST = 'linear-tickets';

    public const array GROUPINGS = ['status', 'cycle', 'project', 'priority', 'label', 'team'];

    public const array ORDERS = ['priority', 'newest', 'updated', 'title'];

    public const array DETAILS = ['priority', 'labels', 'points', 'project', 'cycle', 'pull_request'];

    /** The filters that hold a list of picked values. */
    public const array FILTERS = ['statuses', 'priorities', 'labels', 'projects', 'teams', 'pullRequests'];

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'group' => ['sometimes', 'nullable', Rule::in(self::GROUPINGS)],
            'subgroup' => ['sometimes', 'nullable', Rule::in(self::GROUPINGS)],
            'order' => ['sometimes', Rule::in(self::ORDERS)],
            'details' => ['sometimes', 'array', 'max:20'],
            'details.*' => [Rule::in(self::DETAILS)],
            'collapsed' => ['sometimes', 'array', 'max:200'],
            'collapsed.*' => ['string', 'max:255'],
            'filters' => ['sometimes', 'array:hasThread,' . implode(',', self::FILTERS)],
            'filters.hasThread' => ['sometimes', 'boolean'],
            ...collect(self::FILTERS)->mapWithKeys(fn (string $filter): array => [
                "filters.{$filter}" => ['sometimes', 'array', 'max:50'],
                "filters.{$filter}.*" => ['string', 'max:255'],
            ])->all(),
        ];
    }
}
