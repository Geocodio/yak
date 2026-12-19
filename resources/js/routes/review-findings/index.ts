import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../wayfinder'
/**
* @see \App\Http\Controllers\PrReviews\FindingRatingController::rating
* @see app/Http/Controllers/PrReviews/FindingRatingController.php:21
* @route '/review-findings/{finding}/rating'
*/
export const rating = (args: { finding: number | { id: number } } | [finding: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rating.url(args, options),
    method: 'post',
})

rating.definition = {
    methods: ["post"],
    url: '/review-findings/{finding}/rating',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\PrReviews\FindingRatingController::rating
* @see app/Http/Controllers/PrReviews/FindingRatingController.php:21
* @route '/review-findings/{finding}/rating'
*/
rating.url = (args: { finding: number | { id: number } } | [finding: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { finding: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { finding: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            finding: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        finding: typeof args.finding === 'object'
        ? args.finding.id
        : args.finding,
    }

    return rating.definition.url
            .replace('{finding}', parsedArgs.finding.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\PrReviews\FindingRatingController::rating
* @see app/Http/Controllers/PrReviews/FindingRatingController.php:21
* @route '/review-findings/{finding}/rating'
*/
rating.post = (args: { finding: number | { id: number } } | [finding: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rating.url(args, options),
    method: 'post',
})

const reviewFindings = {
    rating: Object.assign(rating, rating),
}

export default reviewFindings