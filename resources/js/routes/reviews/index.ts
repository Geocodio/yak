import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../wayfinder'
import views from './views'
/**
* @see \App\Http\Controllers\Reviews\ReviewListController::sync
* @see app/Http/Controllers/Reviews/ReviewListController.php:31
* @route '/reviews/sync'
*/
export const sync = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: sync.url(options),
    method: 'post',
})

sync.definition = {
    methods: ["post"],
    url: '/reviews/sync',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::sync
* @see app/Http/Controllers/Reviews/ReviewListController.php:31
* @route '/reviews/sync'
*/
sync.url = (options?: RouteQueryOptions) => {
    return sync.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::sync
* @see app/Http/Controllers/Reviews/ReviewListController.php:31
* @route '/reviews/sync'
*/
sync.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: sync.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewShowController::__invoke
* @see app/Http/Controllers/Reviews/ReviewShowController.php:14
* @route '/reviews/{repoSlug}/{number}'
*/
export const show = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewShowController::__invoke
* @see app/Http/Controllers/Reviews/ReviewShowController.php:14
* @route '/reviews/{repoSlug}/{number}'
*/
show.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return show.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewShowController::__invoke
* @see app/Http/Controllers/Reviews/ReviewShowController.php:14
* @route '/reviews/{repoSlug}/{number}'
*/
show.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewShowController::__invoke
* @see app/Http/Controllers/Reviews/ReviewShowController.php:14
* @route '/reviews/{repoSlug}/{number}'
*/
show.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

const reviews = {
    sync: Object.assign(sync, sync),
    views: Object.assign(views, views),
    show: Object.assign(show, show),
}

export default reviews