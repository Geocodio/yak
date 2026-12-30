import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewViewController::store
* @see app/Http/Controllers/Reviews/ReviewViewController.php:14
* @route '/reviews/views'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/reviews/views',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewViewController::store
* @see app/Http/Controllers/Reviews/ReviewViewController.php:14
* @route '/reviews/views'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewViewController::store
* @see app/Http/Controllers/Reviews/ReviewViewController.php:14
* @route '/reviews/views'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewViewController::destroy
* @see app/Http/Controllers/Reviews/ReviewViewController.php:22
* @route '/reviews/views/{view}'
*/
export const destroy = (args: { view: string | number } | [view: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/reviews/views/{view}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewViewController::destroy
* @see app/Http/Controllers/Reviews/ReviewViewController.php:22
* @route '/reviews/views/{view}'
*/
destroy.url = (args: { view: string | number } | [view: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { view: args }
    }

    if (Array.isArray(args)) {
        args = {
            view: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        view: args.view,
    }

    return destroy.definition.url
            .replace('{view}', parsedArgs.view.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewViewController::destroy
* @see app/Http/Controllers/Reviews/ReviewViewController.php:22
* @route '/reviews/views/{view}'
*/
destroy.delete = (args: { view: string | number } | [view: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

const views = {
    store: Object.assign(store, store),
    destroy: Object.assign(destroy, destroy),
}

export default views