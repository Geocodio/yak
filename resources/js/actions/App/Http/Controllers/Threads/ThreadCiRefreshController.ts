import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadCiRefreshController::__invoke
* @see app/Http/Controllers/Threads/ThreadCiRefreshController.php:15
* @route '/threads/{thread}/ci/refresh'
*/
const ThreadCiRefreshController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadCiRefreshController.url(args, options),
    method: 'post',
})

ThreadCiRefreshController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/ci/refresh',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadCiRefreshController::__invoke
* @see app/Http/Controllers/Threads/ThreadCiRefreshController.php:15
* @route '/threads/{thread}/ci/refresh'
*/
ThreadCiRefreshController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return ThreadCiRefreshController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadCiRefreshController::__invoke
* @see app/Http/Controllers/Threads/ThreadCiRefreshController.php:15
* @route '/threads/{thread}/ci/refresh'
*/
ThreadCiRefreshController.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadCiRefreshController.url(args, options),
    method: 'post',
})

export default ThreadCiRefreshController