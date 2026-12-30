import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::store
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:29
* @route '/threads/{thread}/pull-requests/{row}/armed-merge'
*/
export const store = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/{row}/armed-merge',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::store
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:29
* @route '/threads/{thread}/pull-requests/{row}/armed-merge'
*/
store.url = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            row: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        row: args.row,
    }

    return store.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{row}', parsedArgs.row.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::store
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:29
* @route '/threads/{thread}/pull-requests/{row}/armed-merge'
*/
store.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::destroy
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:38
* @route '/threads/{thread}/pull-requests/{row}/armed-merge'
*/
export const destroy = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/pull-requests/{row}/armed-merge',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::destroy
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:38
* @route '/threads/{thread}/pull-requests/{row}/armed-merge'
*/
destroy.url = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            row: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        row: args.row,
    }

    return destroy.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{row}', parsedArgs.row.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::destroy
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:38
* @route '/threads/{thread}/pull-requests/{row}/armed-merge'
*/
destroy.delete = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::address
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:73
* @route '/threads/{thread}/pull-requests/{row}/armed-merge/address'
*/
export const address = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: address.url(args, options),
    method: 'post',
})

address.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/{row}/armed-merge/address',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::address
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:73
* @route '/threads/{thread}/pull-requests/{row}/armed-merge/address'
*/
address.url = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            row: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        row: args.row,
    }

    return address.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{row}', parsedArgs.row.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::address
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:73
* @route '/threads/{thread}/pull-requests/{row}/armed-merge/address'
*/
address.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: address.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::destroyOutside
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:47
* @route '/threads/{thread}/armed-merges/{armedMerge}'
*/
export const destroyOutside = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroyOutside.url(args, options),
    method: 'delete',
})

destroyOutside.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/armed-merges/{armedMerge}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::destroyOutside
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:47
* @route '/threads/{thread}/armed-merges/{armedMerge}'
*/
destroyOutside.url = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions) => {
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

    return destroyOutside.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{armedMerge}', parsedArgs.armedMerge.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::destroyOutside
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:47
* @route '/threads/{thread}/armed-merges/{armedMerge}'
*/
destroyOutside.delete = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroyOutside.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::rearmOutside
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:57
* @route '/threads/{thread}/armed-merges/{armedMerge}/again'
*/
export const rearmOutside = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rearmOutside.url(args, options),
    method: 'post',
})

rearmOutside.definition = {
    methods: ["post"],
    url: '/threads/{thread}/armed-merges/{armedMerge}/again',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::rearmOutside
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:57
* @route '/threads/{thread}/armed-merges/{armedMerge}/again'
*/
rearmOutside.url = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions) => {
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

    return rearmOutside.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{armedMerge}', parsedArgs.armedMerge.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\ArmedMergeController::rearmOutside
* @see app/Http/Controllers/Threads/PullRequests/ArmedMergeController.php:57
* @route '/threads/{thread}/armed-merges/{armedMerge}/again'
*/
rearmOutside.post = (args: { thread: string | { public_id: string }, armedMerge: string | number } | [thread: string | { public_id: string }, armedMerge: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rearmOutside.url(args, options),
    method: 'post',
})

const ArmedMergeController = { store, destroy, address, destroyOutside, rearmOutside }

export default ArmedMergeController