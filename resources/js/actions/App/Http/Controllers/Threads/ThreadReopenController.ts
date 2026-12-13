import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadReopenController::__invoke
* @see app/Http/Controllers/Threads/ThreadReopenController.php:13
* @route '/threads/{thread}/reopen'
*/
const ThreadReopenController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadReopenController.url(args, options),
    method: 'post',
})

ThreadReopenController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/reopen',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReopenController::__invoke
* @see app/Http/Controllers/Threads/ThreadReopenController.php:13
* @route '/threads/{thread}/reopen'
*/
ThreadReopenController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return ThreadReopenController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReopenController::__invoke
* @see app/Http/Controllers/Threads/ThreadReopenController.php:13
* @route '/threads/{thread}/reopen'
*/
ThreadReopenController.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadReopenController.url(args, options),
    method: 'post',
})

export default ThreadReopenController