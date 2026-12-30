import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\UsageCoverController::store
* @see app/Http/Controllers/UsageCoverController.php:17
* @route '/usage/accounts/{account}/cover'
*/
export const store = (args: { account: number | { id: number } } | [account: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/usage/accounts/{account}/cover',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\UsageCoverController::store
* @see app/Http/Controllers/UsageCoverController.php:17
* @route '/usage/accounts/{account}/cover'
*/
store.url = (args: { account: number | { id: number } } | [account: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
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

    return store.definition.url
            .replace('{account}', parsedArgs.account.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\UsageCoverController::store
* @see app/Http/Controllers/UsageCoverController.php:17
* @route '/usage/accounts/{account}/cover'
*/
store.post = (args: { account: number | { id: number } } | [account: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\UsageCoverController::destroy
* @see app/Http/Controllers/UsageCoverController.php:24
* @route '/usage/accounts/{account}/cover'
*/
export const destroy = (args: { account: number | { id: number } } | [account: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/usage/accounts/{account}/cover',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\UsageCoverController::destroy
* @see app/Http/Controllers/UsageCoverController.php:24
* @route '/usage/accounts/{account}/cover'
*/
destroy.url = (args: { account: number | { id: number } } | [account: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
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

    return destroy.definition.url
            .replace('{account}', parsedArgs.account.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\UsageCoverController::destroy
* @see app/Http/Controllers/UsageCoverController.php:24
* @route '/usage/accounts/{account}/cover'
*/
destroy.delete = (args: { account: number | { id: number } } | [account: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

const cover = {
    store: Object.assign(store, store),
    destroy: Object.assign(destroy, destroy),
}

export default cover