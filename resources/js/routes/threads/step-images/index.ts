import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadStepImageController::__invoke
* @see app/Http/Controllers/Threads/ThreadStepImageController.php:18
* @route '/threads/{thread}/step-images/{image}'
*/
export const show = (args: { thread: string | { public_id: string }, image: string | number } | [thread: string | { public_id: string }, image: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/step-images/{image}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadStepImageController::__invoke
* @see app/Http/Controllers/Threads/ThreadStepImageController.php:18
* @route '/threads/{thread}/step-images/{image}'
*/
show.url = (args: { thread: string | { public_id: string }, image: string | number } | [thread: string | { public_id: string }, image: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            image: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        image: args.image,
    }

    return show.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{image}', parsedArgs.image.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadStepImageController::__invoke
* @see app/Http/Controllers/Threads/ThreadStepImageController.php:18
* @route '/threads/{thread}/step-images/{image}'
*/
show.get = (args: { thread: string | { public_id: string }, image: string | number } | [thread: string | { public_id: string }, image: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadStepImageController::__invoke
* @see app/Http/Controllers/Threads/ThreadStepImageController.php:18
* @route '/threads/{thread}/step-images/{image}'
*/
show.head = (args: { thread: string | { public_id: string }, image: string | number } | [thread: string | { public_id: string }, image: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

const stepImages = {
    show: Object.assign(show, show),
}

export default stepImages