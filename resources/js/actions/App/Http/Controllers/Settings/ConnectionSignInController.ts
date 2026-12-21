import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::callback
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:68
* @route '/settings/connections/callback'
*/
export const callback = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: callback.url(options),
    method: 'get',
})

callback.definition = {
    methods: ["get","head"],
    url: '/settings/connections/callback',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::callback
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:68
* @route '/settings/connections/callback'
*/
callback.url = (options?: RouteQueryOptions) => {
    return callback.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::callback
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:68
* @route '/settings/connections/callback'
*/
callback.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: callback.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::callback
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:68
* @route '/settings/connections/callback'
*/
callback.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: callback.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::start
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:42
* @route '/settings/connections/{connection}/sign-in'
*/
export const start = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: start.url(args, options),
    method: 'get',
})

start.definition = {
    methods: ["get","head"],
    url: '/settings/connections/{connection}/sign-in',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::start
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:42
* @route '/settings/connections/{connection}/sign-in'
*/
start.url = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { connection: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { connection: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            connection: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        connection: typeof args.connection === 'object'
        ? args.connection.public_id
        : args.connection,
    }

    return start.definition.url
            .replace('{connection}', parsedArgs.connection.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::start
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:42
* @route '/settings/connections/{connection}/sign-in'
*/
start.get = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: start.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::start
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:42
* @route '/settings/connections/{connection}/sign-in'
*/
start.head = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: start.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::destroy
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:101
* @route '/settings/connections/{connection}/sign-in'
*/
export const destroy = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/settings/connections/{connection}/sign-in',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::destroy
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:101
* @route '/settings/connections/{connection}/sign-in'
*/
destroy.url = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { connection: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { connection: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            connection: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        connection: typeof args.connection === 'object'
        ? args.connection.public_id
        : args.connection,
    }

    return destroy.definition.url
            .replace('{connection}', parsedArgs.connection.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ConnectionSignInController::destroy
* @see app/Http/Controllers/Settings/ConnectionSignInController.php:101
* @route '/settings/connections/{connection}/sign-in'
*/
destroy.delete = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

const ConnectionSignInController = { callback, start, destroy }

export default ConnectionSignInController