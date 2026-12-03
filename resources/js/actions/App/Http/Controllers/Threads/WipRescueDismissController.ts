import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\WipRescueDismissController::__invoke
* @see app/Http/Controllers/Threads/WipRescueDismissController.php:17
* @route '/threads/{thread}/wip-rescue/dismiss'
*/
const WipRescueDismissController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: WipRescueDismissController.url(args, options),
    method: 'post',
})

WipRescueDismissController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/wip-rescue/dismiss',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\WipRescueDismissController::__invoke
* @see app/Http/Controllers/Threads/WipRescueDismissController.php:17
* @route '/threads/{thread}/wip-rescue/dismiss'
*/
WipRescueDismissController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return WipRescueDismissController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\WipRescueDismissController::__invoke
* @see app/Http/Controllers/Threads/WipRescueDismissController.php:17
* @route '/threads/{thread}/wip-rescue/dismiss'
*/
WipRescueDismissController.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: WipRescueDismissController.url(args, options),
    method: 'post',
})

export default WipRescueDismissController