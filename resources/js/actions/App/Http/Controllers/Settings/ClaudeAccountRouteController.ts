import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::update
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:25
* @route '/settings/claude-accounts/routes'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/settings/claude-accounts/routes',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::update
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:25
* @route '/settings/claude-accounts/routes'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::update
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:25
* @route '/settings/claude-accounts/routes'
*/
update.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::fallback
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:45
* @route '/settings/claude-accounts/fallback'
*/
export const fallback = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: fallback.url(options),
    method: 'put',
})

fallback.definition = {
    methods: ["put"],
    url: '/settings/claude-accounts/fallback',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::fallback
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:45
* @route '/settings/claude-accounts/fallback'
*/
fallback.url = (options?: RouteQueryOptions) => {
    return fallback.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::fallback
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:45
* @route '/settings/claude-accounts/fallback'
*/
fallback.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: fallback.url(options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::standIn
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:58
* @route '/settings/claude-accounts/{account}/stand-in'
*/
export const standIn = (args: { account: string | number | { id: string | number } } | [account: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: standIn.url(args, options),
    method: 'post',
})

standIn.definition = {
    methods: ["post"],
    url: '/settings/claude-accounts/{account}/stand-in',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::standIn
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:58
* @route '/settings/claude-accounts/{account}/stand-in'
*/
standIn.url = (args: { account: string | number | { id: string | number } } | [account: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { account: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { account: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            account: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        account: typeof args.account === 'object'
        ? args.account.id
        : args.account,
    }

    return standIn.definition.url
            .replace('{account}', parsedArgs.account.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::standIn
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:58
* @route '/settings/claude-accounts/{account}/stand-in'
*/
standIn.post = (args: { account: string | number | { id: string | number } } | [account: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: standIn.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::endStandIn
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:74
* @route '/settings/claude-accounts/{account}/stand-in'
*/
export const endStandIn = (args: { account: string | number | { id: string | number } } | [account: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: endStandIn.url(args, options),
    method: 'delete',
})

endStandIn.definition = {
    methods: ["delete"],
    url: '/settings/claude-accounts/{account}/stand-in',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::endStandIn
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:74
* @route '/settings/claude-accounts/{account}/stand-in'
*/
endStandIn.url = (args: { account: string | number | { id: string | number } } | [account: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { account: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { account: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            account: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        account: typeof args.account === 'object'
        ? args.account.id
        : args.account,
    }

    return endStandIn.definition.url
            .replace('{account}', parsedArgs.account.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::endStandIn
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:74
* @route '/settings/claude-accounts/{account}/stand-in'
*/
endStandIn.delete = (args: { account: string | number | { id: string | number } } | [account: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: endStandIn.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::runStoppedReviews
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:82
* @route '/settings/claude-accounts/{account}/stopped-reviews'
*/
export const runStoppedReviews = (args: { account: string | number | { id: string | number } } | [account: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: runStoppedReviews.url(args, options),
    method: 'post',
})

runStoppedReviews.definition = {
    methods: ["post"],
    url: '/settings/claude-accounts/{account}/stopped-reviews',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::runStoppedReviews
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:82
* @route '/settings/claude-accounts/{account}/stopped-reviews'
*/
runStoppedReviews.url = (args: { account: string | number | { id: string | number } } | [account: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { account: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { account: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            account: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        account: typeof args.account === 'object'
        ? args.account.id
        : args.account,
    }

    return runStoppedReviews.definition.url
            .replace('{account}', parsedArgs.account.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::runStoppedReviews
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:82
* @route '/settings/claude-accounts/{account}/stopped-reviews'
*/
runStoppedReviews.post = (args: { account: string | number | { id: string | number } } | [account: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: runStoppedReviews.url(args, options),
    method: 'post',
})

const ClaudeAccountRouteController = { update, fallback, standIn, endStandIn, runStoppedReviews }

export default ClaudeAccountRouteController