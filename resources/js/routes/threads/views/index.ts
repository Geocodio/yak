import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::store
* @see app/Http/Controllers/Threads/ThreadListViewController.php:18
* @route '/threads/views'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/threads/views',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::store
* @see app/Http/Controllers/Threads/ThreadListViewController.php:18
* @route '/threads/views'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::store
* @see app/Http/Controllers/Threads/ThreadListViewController.php:18
* @route '/threads/views'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::update
* @see app/Http/Controllers/Threads/ThreadListViewController.php:31
* @route '/threads/views/{view}'
*/
export const update = (args: { view: number | { id: number } } | [view: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/threads/views/{view}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::update
* @see app/Http/Controllers/Threads/ThreadListViewController.php:31
* @route '/threads/views/{view}'
*/
update.url = (args: { view: number | { id: number } } | [view: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { view: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { view: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            view: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        view: typeof args.view === 'object'
        ? args.view.id
        : args.view,
    }

    return update.definition.url
            .replace('{view}', parsedArgs.view.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::update
* @see app/Http/Controllers/Threads/ThreadListViewController.php:31
* @route '/threads/views/{view}'
*/
update.patch = (args: { view: number | { id: number } } | [view: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::destroy
* @see app/Http/Controllers/Threads/ThreadListViewController.php:45
* @route '/threads/views/{view}'
*/
export const destroy = (args: { view: number | { id: number } } | [view: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/threads/views/{view}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::destroy
* @see app/Http/Controllers/Threads/ThreadListViewController.php:45
* @route '/threads/views/{view}'
*/
destroy.url = (args: { view: number | { id: number } } | [view: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { view: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { view: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            view: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        view: typeof args.view === 'object'
        ? args.view.id
        : args.view,
    }

    return destroy.definition.url
            .replace('{view}', parsedArgs.view.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::destroy
* @see app/Http/Controllers/Threads/ThreadListViewController.php:45
* @route '/threads/views/{view}'
*/
destroy.delete = (args: { view: number | { id: number } } | [view: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::hidden
* @see app/Http/Controllers/Threads/ThreadListViewController.php:57
* @route '/threads/views/{view}/hidden'
*/
export const hidden = (args: { view: number | { id: number } } | [view: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: hidden.url(args, options),
    method: 'post',
})

hidden.definition = {
    methods: ["post"],
    url: '/threads/views/{view}/hidden',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::hidden
* @see app/Http/Controllers/Threads/ThreadListViewController.php:57
* @route '/threads/views/{view}/hidden'
*/
hidden.url = (args: { view: number | { id: number } } | [view: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { view: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { view: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            view: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        view: typeof args.view === 'object'
        ? args.view.id
        : args.view,
    }

    return hidden.definition.url
            .replace('{view}', parsedArgs.view.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadListViewController::hidden
* @see app/Http/Controllers/Threads/ThreadListViewController.php:57
* @route '/threads/views/{view}/hidden'
*/
hidden.post = (args: { view: number | { id: number } } | [view: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: hidden.url(args, options),
    method: 'post',
})

const views = {
    store: Object.assign(store, store),
    update: Object.assign(update, update),
    destroy: Object.assign(destroy, destroy),
    hidden: Object.assign(hidden, hidden),
}

export default views