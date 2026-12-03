import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../wayfinder'
/**
* @see \App\Http\Controllers\WalkthroughController::show
* @see app/Http/Controllers/WalkthroughController.php:19
* @route '/walkthroughs/{task}'
*/
export const show = (args: { task: string | number } | [task: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/walkthroughs/{task}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\WalkthroughController::show
* @see app/Http/Controllers/WalkthroughController.php:19
* @route '/walkthroughs/{task}'
*/
show.url = (args: { task: string | number } | [task: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { task: args }
    }

    if (Array.isArray(args)) {
        args = {
            task: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        task: args.task,
    }

    return show.definition.url
            .replace('{task}', parsedArgs.task.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\WalkthroughController::show
* @see app/Http/Controllers/WalkthroughController.php:19
* @route '/walkthroughs/{task}'
*/
show.get = (args: { task: string | number } | [task: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\WalkthroughController::show
* @see app/Http/Controllers/WalkthroughController.php:19
* @route '/walkthroughs/{task}'
*/
show.head = (args: { task: string | number } | [task: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\WalkthroughController::video
* @see app/Http/Controllers/WalkthroughController.php:30
* @route '/walkthroughs/{task}/video'
*/
export const video = (args: { task: string | number } | [task: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: video.url(args, options),
    method: 'get',
})

video.definition = {
    methods: ["get","head"],
    url: '/walkthroughs/{task}/video',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\WalkthroughController::video
* @see app/Http/Controllers/WalkthroughController.php:30
* @route '/walkthroughs/{task}/video'
*/
video.url = (args: { task: string | number } | [task: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { task: args }
    }

    if (Array.isArray(args)) {
        args = {
            task: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        task: args.task,
    }

    return video.definition.url
            .replace('{task}', parsedArgs.task.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\WalkthroughController::video
* @see app/Http/Controllers/WalkthroughController.php:30
* @route '/walkthroughs/{task}/video'
*/
video.get = (args: { task: string | number } | [task: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: video.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\WalkthroughController::video
* @see app/Http/Controllers/WalkthroughController.php:30
* @route '/walkthroughs/{task}/video'
*/
video.head = (args: { task: string | number } | [task: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: video.url(args, options),
    method: 'head',
})

const walkthroughs = {
    show: Object.assign(show, show),
    video: Object.assign(video, video),
}

export default walkthroughs