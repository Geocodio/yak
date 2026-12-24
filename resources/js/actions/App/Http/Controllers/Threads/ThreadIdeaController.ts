import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadIdeaController::__invoke
* @see app/Http/Controllers/Threads/ThreadIdeaController.php:16
* @route '/threads/{thread}/idea'
*/
const ThreadIdeaController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadIdeaController.url(args, options),
    method: 'put',
})

ThreadIdeaController.definition = {
    methods: ["put"],
    url: '/threads/{thread}/idea',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\ThreadIdeaController::__invoke
* @see app/Http/Controllers/Threads/ThreadIdeaController.php:16
* @route '/threads/{thread}/idea'
*/
ThreadIdeaController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return ThreadIdeaController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadIdeaController::__invoke
* @see app/Http/Controllers/Threads/ThreadIdeaController.php:16
* @route '/threads/{thread}/idea'
*/
ThreadIdeaController.put = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadIdeaController.url(args, options),
    method: 'put',
})

export default ThreadIdeaController