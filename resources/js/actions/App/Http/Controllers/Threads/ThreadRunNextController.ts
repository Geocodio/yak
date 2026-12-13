import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadRunNextController::__invoke
* @see app/Http/Controllers/Threads/ThreadRunNextController.php:20
* @route '/threads/{thread}/run-next'
*/
const ThreadRunNextController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadRunNextController.url(args, options),
    method: 'post',
})

ThreadRunNextController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/run-next',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadRunNextController::__invoke
* @see app/Http/Controllers/Threads/ThreadRunNextController.php:20
* @route '/threads/{thread}/run-next'
*/
ThreadRunNextController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return ThreadRunNextController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadRunNextController::__invoke
* @see app/Http/Controllers/Threads/ThreadRunNextController.php:20
* @route '/threads/{thread}/run-next'
*/
ThreadRunNextController.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadRunNextController.url(args, options),
    method: 'post',
})

export default ThreadRunNextController