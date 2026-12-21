import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\ConnectionController::index
* @see app/Http/Controllers/Settings/ConnectionController.php:44
* @route '/settings/connections'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/settings/connections',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\ConnectionController::index
* @see app/Http/Controllers/Settings/ConnectionController.php:44
* @route '/settings/connections'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ConnectionController::index
* @see app/Http/Controllers/Settings/ConnectionController.php:44
* @route '/settings/connections'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\ConnectionController::index
* @see app/Http/Controllers/Settings/ConnectionController.php:44
* @route '/settings/connections'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\ConnectionController::store
* @see app/Http/Controllers/Settings/ConnectionController.php:58
* @route '/settings/connections'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/settings/connections',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Settings\ConnectionController::store
* @see app/Http/Controllers/Settings/ConnectionController.php:58
* @route '/settings/connections'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ConnectionController::store
* @see app/Http/Controllers/Settings/ConnectionController.php:58
* @route '/settings/connections'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Settings\ConnectionController::update
* @see app/Http/Controllers/Settings/ConnectionController.php:98
* @route '/settings/connections/{connection}'
*/
export const update = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/settings/connections/{connection}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\ConnectionController::update
* @see app/Http/Controllers/Settings/ConnectionController.php:98
* @route '/settings/connections/{connection}'
*/
update.url = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return update.definition.url
            .replace('{connection}', parsedArgs.connection.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ConnectionController::update
* @see app/Http/Controllers/Settings/ConnectionController.php:98
* @route '/settings/connections/{connection}'
*/
update.patch = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Settings\ConnectionController::destroy
* @see app/Http/Controllers/Settings/ConnectionController.php:162
* @route '/settings/connections/{connection}'
*/
export const destroy = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/settings/connections/{connection}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Settings\ConnectionController::destroy
* @see app/Http/Controllers/Settings/ConnectionController.php:162
* @route '/settings/connections/{connection}'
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
* @see \App\Http\Controllers\Settings\ConnectionController::destroy
* @see app/Http/Controllers/Settings/ConnectionController.php:162
* @route '/settings/connections/{connection}'
*/
destroy.delete = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Settings\ConnectionController::check
* @see app/Http/Controllers/Settings/ConnectionController.php:181
* @route '/settings/connections/{connection}/check'
*/
export const check = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: check.url(args, options),
    method: 'post',
})

check.definition = {
    methods: ["post"],
    url: '/settings/connections/{connection}/check',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Settings\ConnectionController::check
* @see app/Http/Controllers/Settings/ConnectionController.php:181
* @route '/settings/connections/{connection}/check'
*/
check.url = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return check.definition.url
            .replace('{connection}', parsedArgs.connection.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ConnectionController::check
* @see app/Http/Controllers/Settings/ConnectionController.php:181
* @route '/settings/connections/{connection}/check'
*/
check.post = (args: { connection: string | { public_id: string } } | [connection: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: check.url(args, options),
    method: 'post',
})

const ConnectionController = { index, store, update, destroy, check }

export default ConnectionController