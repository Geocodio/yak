import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadUsageLimitCheckController::__invoke
* @see app/Http/Controllers/Threads/ThreadUsageLimitCheckController.php:19
* @route '/threads/{thread}/usage-limit/check'
*/
const ThreadUsageLimitCheckController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadUsageLimitCheckController.url(args, options),
    method: 'post',
})

ThreadUsageLimitCheckController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/usage-limit/check',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadUsageLimitCheckController::__invoke
* @see app/Http/Controllers/Threads/ThreadUsageLimitCheckController.php:19
* @route '/threads/{thread}/usage-limit/check'
*/
ThreadUsageLimitCheckController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return ThreadUsageLimitCheckController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadUsageLimitCheckController::__invoke
* @see app/Http/Controllers/Threads/ThreadUsageLimitCheckController.php:19
* @route '/threads/{thread}/usage-limit/check'
*/
ThreadUsageLimitCheckController.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadUsageLimitCheckController.url(args, options),
    method: 'post',
})

export default ThreadUsageLimitCheckController