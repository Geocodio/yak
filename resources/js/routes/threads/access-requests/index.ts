import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadAccessRequestController::store
* @see app/Http/Controllers/Threads/ThreadAccessRequestController.php:27
* @route '/threads/{threadId}/access-request'
*/
export const store = (args: { threadId: string | number } | [threadId: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/threads/{threadId}/access-request',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadAccessRequestController::store
* @see app/Http/Controllers/Threads/ThreadAccessRequestController.php:27
* @route '/threads/{threadId}/access-request'
*/
store.url = (args: { threadId: string | number } | [threadId: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { threadId: args }
    }

    if (Array.isArray(args)) {
        args = {
            threadId: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        threadId: args.threadId,
    }

    return store.definition.url
            .replace('{threadId}', parsedArgs.threadId.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadAccessRequestController::store
* @see app/Http/Controllers/Threads/ThreadAccessRequestController.php:27
* @route '/threads/{threadId}/access-request'
*/
store.post = (args: { threadId: string | number } | [threadId: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadAccessRequestController::approve
* @see app/Http/Controllers/Threads/ThreadAccessRequestController.php:43
* @route '/threads/{thread}/access-requests/{accessRequest}/approve'
*/
export const approve = (args: { thread: string | { public_id: string }, accessRequest: number | { id: number } } | [thread: string | { public_id: string }, accessRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: approve.url(args, options),
    method: 'post',
})

approve.definition = {
    methods: ["post"],
    url: '/threads/{thread}/access-requests/{accessRequest}/approve',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadAccessRequestController::approve
* @see app/Http/Controllers/Threads/ThreadAccessRequestController.php:43
* @route '/threads/{thread}/access-requests/{accessRequest}/approve'
*/
approve.url = (args: { thread: string | { public_id: string }, accessRequest: number | { id: number } } | [thread: string | { public_id: string }, accessRequest: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            accessRequest: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        accessRequest: typeof args.accessRequest === 'object'
        ? args.accessRequest.id
        : args.accessRequest,
    }

    return approve.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{accessRequest}', parsedArgs.accessRequest.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadAccessRequestController::approve
* @see app/Http/Controllers/Threads/ThreadAccessRequestController.php:43
* @route '/threads/{thread}/access-requests/{accessRequest}/approve'
*/
approve.post = (args: { thread: string | { public_id: string }, accessRequest: number | { id: number } } | [thread: string | { public_id: string }, accessRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: approve.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadAccessRequestController::decline
* @see app/Http/Controllers/Threads/ThreadAccessRequestController.php:50
* @route '/threads/{thread}/access-requests/{accessRequest}/decline'
*/
export const decline = (args: { thread: string | { public_id: string }, accessRequest: number | { id: number } } | [thread: string | { public_id: string }, accessRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: decline.url(args, options),
    method: 'post',
})

decline.definition = {
    methods: ["post"],
    url: '/threads/{thread}/access-requests/{accessRequest}/decline',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadAccessRequestController::decline
* @see app/Http/Controllers/Threads/ThreadAccessRequestController.php:50
* @route '/threads/{thread}/access-requests/{accessRequest}/decline'
*/
decline.url = (args: { thread: string | { public_id: string }, accessRequest: number | { id: number } } | [thread: string | { public_id: string }, accessRequest: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            accessRequest: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        accessRequest: typeof args.accessRequest === 'object'
        ? args.accessRequest.id
        : args.accessRequest,
    }

    return decline.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{accessRequest}', parsedArgs.accessRequest.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadAccessRequestController::decline
* @see app/Http/Controllers/Threads/ThreadAccessRequestController.php:50
* @route '/threads/{thread}/access-requests/{accessRequest}/decline'
*/
decline.post = (args: { thread: string | { public_id: string }, accessRequest: number | { id: number } } | [thread: string | { public_id: string }, accessRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: decline.url(args, options),
    method: 'post',
})

const accessRequests = {
    store: Object.assign(store, store),
    approve: Object.assign(approve, approve),
    decline: Object.assign(decline, decline),
}

export default accessRequests