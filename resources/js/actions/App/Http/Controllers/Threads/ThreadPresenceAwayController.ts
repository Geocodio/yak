import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadPresenceAwayController::__invoke
* @see app/Http/Controllers/Threads/ThreadPresenceAwayController.php:18
* @route '/threads/{thread}/presence-away'
*/
const ThreadPresenceAwayController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadPresenceAwayController.url(args, options),
    method: 'put',
})

ThreadPresenceAwayController.definition = {
    methods: ["put"],
    url: '/threads/{thread}/presence-away',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\ThreadPresenceAwayController::__invoke
* @see app/Http/Controllers/Threads/ThreadPresenceAwayController.php:18
* @route '/threads/{thread}/presence-away'
*/
ThreadPresenceAwayController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return ThreadPresenceAwayController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadPresenceAwayController::__invoke
* @see app/Http/Controllers/Threads/ThreadPresenceAwayController.php:18
* @route '/threads/{thread}/presence-away'
*/
ThreadPresenceAwayController.put = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadPresenceAwayController.url(args, options),
    method: 'put',
})

export default ThreadPresenceAwayController