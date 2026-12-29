import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::destroy
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:47
* @route '/threads/{thread}/armed-merges/{armedMerge}'
*/
export const destroy = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/armed-merges/{armedMerge}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::destroy
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:47
* @route '/threads/{thread}/armed-merges/{armedMerge}'
*/
destroy.url = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            armedMerge: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        armedMerge: args.armedMerge,
    }

    return destroy.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{armedMerge}', parsedArgs.armedMerge.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::destroy
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:47
* @route '/threads/{thread}/armed-merges/{armedMerge}'
*/
destroy.delete = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::again
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:57
* @route '/threads/{thread}/armed-merges/{armedMerge}/again'
*/
export const again = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: again.url(args, options),
    method: 'post',
})

again.definition = {
    methods: ["post"],
    url: '/threads/{thread}/armed-merges/{armedMerge}/again',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::again
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:57
* @route '/threads/{thread}/armed-merges/{armedMerge}/again'
*/
again.url = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            armedMerge: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        armedMerge: args.armedMerge,
    }

    return again.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{armedMerge}', parsedArgs.armedMerge.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::again
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:57
* @route '/threads/{thread}/armed-merges/{armedMerge}/again'
*/
again.post = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: again.url(args, options),
    method: 'post',
})

const armedMerges = {
    destroy: Object.assign(destroy, destroy),
    again: Object.assign(again, again),
}

export default armedMerges