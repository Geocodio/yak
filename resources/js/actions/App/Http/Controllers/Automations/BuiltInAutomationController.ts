import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::update
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:20
* @route '/automations/built-in/{builtIn}'
*/
export const update = (args: { builtIn: string | number } | [builtIn: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/automations/built-in/{builtIn}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::update
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:20
* @route '/automations/built-in/{builtIn}'
*/
update.url = (args: { builtIn: string | number } | [builtIn: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { builtIn: args }
    }

    if (Array.isArray(args)) {
        args = {
            builtIn: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        builtIn: args.builtIn,
    }

    return update.definition.url
            .replace('{builtIn}', parsedArgs.builtIn.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::update
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:20
* @route '/automations/built-in/{builtIn}'
*/
update.patch = (args: { builtIn: string | number } | [builtIn: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::updateSentryPolicy
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:39
* @route '/automations/built-in/sentry/policy'
*/
export const updateSentryPolicy = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: updateSentryPolicy.url(options),
    method: 'put',
})

updateSentryPolicy.definition = {
    methods: ["put"],
    url: '/automations/built-in/sentry/policy',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::updateSentryPolicy
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:39
* @route '/automations/built-in/sentry/policy'
*/
updateSentryPolicy.url = (options?: RouteQueryOptions) => {
    return updateSentryPolicy.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::updateSentryPolicy
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:39
* @route '/automations/built-in/sentry/policy'
*/
updateSentryPolicy.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: updateSentryPolicy.url(options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::runs
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:48
* @route '/automations/built-in/{builtIn}/runs'
*/
export const runs = (args: { builtIn: string | number } | [builtIn: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: runs.url(args, options),
    method: 'get',
})

runs.definition = {
    methods: ["get","head"],
    url: '/automations/built-in/{builtIn}/runs',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::runs
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:48
* @route '/automations/built-in/{builtIn}/runs'
*/
runs.url = (args: { builtIn: string | number } | [builtIn: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { builtIn: args }
    }

    if (Array.isArray(args)) {
        args = {
            builtIn: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        builtIn: args.builtIn,
    }

    return runs.definition.url
            .replace('{builtIn}', parsedArgs.builtIn.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::runs
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:48
* @route '/automations/built-in/{builtIn}/runs'
*/
runs.get = (args: { builtIn: string | number } | [builtIn: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: runs.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::runs
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:48
* @route '/automations/built-in/{builtIn}/runs'
*/
runs.head = (args: { builtIn: string | number } | [builtIn: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: runs.url(args, options),
    method: 'head',
})

const BuiltInAutomationController = { update, updateSentryPolicy, runs }

export default BuiltInAutomationController