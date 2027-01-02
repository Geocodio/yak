import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\DrainServerController::store
* @see app/Http/Controllers/DrainServerController.php:16
* @route '/system/servers/{server}/drain'
*/
export const store = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/system/servers/{server}/drain',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\DrainServerController::store
* @see app/Http/Controllers/DrainServerController.php:16
* @route '/system/servers/{server}/drain'
*/
store.url = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { server: args }
    }

    if (Array.isArray(args)) {
        args = {
            server: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        server: args.server,
    }

    return store.definition.url
            .replace('{server}', parsedArgs.server.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\DrainServerController::store
* @see app/Http/Controllers/DrainServerController.php:16
* @route '/system/servers/{server}/drain'
*/
store.post = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\DrainServerController::destroy
* @see app/Http/Controllers/DrainServerController.php:23
* @route '/system/servers/{server}/drain'
*/
export const destroy = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/system/servers/{server}/drain',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\DrainServerController::destroy
* @see app/Http/Controllers/DrainServerController.php:23
* @route '/system/servers/{server}/drain'
*/
destroy.url = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { server: args }
    }

    if (Array.isArray(args)) {
        args = {
            server: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        server: args.server,
    }

    return destroy.definition.url
            .replace('{server}', parsedArgs.server.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\DrainServerController::destroy
* @see app/Http/Controllers/DrainServerController.php:23
* @route '/system/servers/{server}/drain'
*/
destroy.delete = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

const drain = {
    store: Object.assign(store, store),
    destroy: Object.assign(destroy, destroy),
}

export default drain