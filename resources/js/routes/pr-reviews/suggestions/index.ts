import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::applyPrompts
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:59
* @route '/pr-reviews/suggestions/apply-prompts'
*/
export const applyPrompts = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: applyPrompts.url(options),
    method: 'post',
})

applyPrompts.definition = {
    methods: ["post"],
    url: '/pr-reviews/suggestions/apply-prompts',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::applyPrompts
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:59
* @route '/pr-reviews/suggestions/apply-prompts'
*/
applyPrompts.url = (options?: RouteQueryOptions) => {
    return applyPrompts.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::applyPrompts
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:59
* @route '/pr-reviews/suggestions/apply-prompts'
*/
applyPrompts.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: applyPrompts.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::apply
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:23
* @route '/pr-reviews/suggestions/{suggestion}/apply'
*/
export const apply = (args: { suggestion: number | { id: number } } | [suggestion: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: apply.url(args, options),
    method: 'post',
})

apply.definition = {
    methods: ["post"],
    url: '/pr-reviews/suggestions/{suggestion}/apply',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::apply
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:23
* @route '/pr-reviews/suggestions/{suggestion}/apply'
*/
apply.url = (args: { suggestion: number | { id: number } } | [suggestion: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { suggestion: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { suggestion: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            suggestion: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        suggestion: typeof args.suggestion === 'object'
        ? args.suggestion.id
        : args.suggestion,
    }

    return apply.definition.url
            .replace('{suggestion}', parsedArgs.suggestion.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::apply
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:23
* @route '/pr-reviews/suggestions/{suggestion}/apply'
*/
apply.post = (args: { suggestion: number | { id: number } } | [suggestion: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: apply.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::dismiss
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:39
* @route '/pr-reviews/suggestions/{suggestion}/dismiss'
*/
export const dismiss = (args: { suggestion: number | { id: number } } | [suggestion: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: dismiss.url(args, options),
    method: 'post',
})

dismiss.definition = {
    methods: ["post"],
    url: '/pr-reviews/suggestions/{suggestion}/dismiss',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::dismiss
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:39
* @route '/pr-reviews/suggestions/{suggestion}/dismiss'
*/
dismiss.url = (args: { suggestion: number | { id: number } } | [suggestion: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { suggestion: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { suggestion: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            suggestion: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        suggestion: typeof args.suggestion === 'object'
        ? args.suggestion.id
        : args.suggestion,
    }

    return dismiss.definition.url
            .replace('{suggestion}', parsedArgs.suggestion.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::dismiss
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:39
* @route '/pr-reviews/suggestions/{suggestion}/dismiss'
*/
dismiss.post = (args: { suggestion: number | { id: number } } | [suggestion: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: dismiss.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::openPullRequest
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:97
* @route '/pr-reviews/suggestions/{suggestion}/open-pull-request'
*/
export const openPullRequest = (args: { suggestion: number | { id: number } } | [suggestion: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: openPullRequest.url(args, options),
    method: 'post',
})

openPullRequest.definition = {
    methods: ["post"],
    url: '/pr-reviews/suggestions/{suggestion}/open-pull-request',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::openPullRequest
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:97
* @route '/pr-reviews/suggestions/{suggestion}/open-pull-request'
*/
openPullRequest.url = (args: { suggestion: number | { id: number } } | [suggestion: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { suggestion: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { suggestion: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            suggestion: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        suggestion: typeof args.suggestion === 'object'
        ? args.suggestion.id
        : args.suggestion,
    }

    return openPullRequest.definition.url
            .replace('{suggestion}', parsedArgs.suggestion.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\PrReviews\ReviewTuningSuggestionController::openPullRequest
* @see app/Http/Controllers/PrReviews/ReviewTuningSuggestionController.php:97
* @route '/pr-reviews/suggestions/{suggestion}/open-pull-request'
*/
openPullRequest.post = (args: { suggestion: number | { id: number } } | [suggestion: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: openPullRequest.url(args, options),
    method: 'post',
})

const suggestions = {
    applyPrompts: Object.assign(applyPrompts, applyPrompts),
    apply: Object.assign(apply, apply),
    dismiss: Object.assign(dismiss, dismiss),
    openPullRequest: Object.assign(openPullRequest, openPullRequest),
}

export default suggestions