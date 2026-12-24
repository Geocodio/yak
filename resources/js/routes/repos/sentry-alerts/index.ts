import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Repositories\SentryAlertController::retry
* @see app/Http/Controllers/Repositories/SentryAlertController.php:15
* @route '/repos/{repository}/sentry-alerts/retry'
*/
export const retry = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(args, options),
    method: 'post',
})

retry.definition = {
    methods: ["post"],
    url: '/repos/{repository}/sentry-alerts/retry',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\SentryAlertController::retry
* @see app/Http/Controllers/Repositories/SentryAlertController.php:15
* @route '/repos/{repository}/sentry-alerts/retry'
*/
retry.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { repository: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'slug' in args) {
        args = { repository: args.slug }
    }

    if (Array.isArray(args)) {
        args = {
            repository: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repository: typeof args.repository === 'object'
        ? args.repository.slug
        : args.repository,
    }

    return retry.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\SentryAlertController::retry
* @see app/Http/Controllers/Repositories/SentryAlertController.php:15
* @route '/repos/{repository}/sentry-alerts/retry'
*/
retry.post = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(args, options),
    method: 'post',
})

const sentryAlerts = {
    retry: Object.assign(retry, retry),
}

export default sentryAlerts