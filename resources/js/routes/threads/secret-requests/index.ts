import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::approve
* @see app/Http/Controllers/Threads/ThreadSecretController.php:32
* @route '/threads/{thread}/secret-requests/{secretRequest}/approval'
*/
export const approve = (args: { thread: string | { public_id: string }, secretRequest: number | { id: number } } | [thread: string | { public_id: string }, secretRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: approve.url(args, options),
    method: 'post',
})

approve.definition = {
    methods: ["post"],
    url: '/threads/{thread}/secret-requests/{secretRequest}/approval',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::approve
* @see app/Http/Controllers/Threads/ThreadSecretController.php:32
* @route '/threads/{thread}/secret-requests/{secretRequest}/approval'
*/
approve.url = (args: { thread: string | { public_id: string }, secretRequest: number | { id: number } } | [thread: string | { public_id: string }, secretRequest: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            secretRequest: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        secretRequest: typeof args.secretRequest === 'object'
        ? args.secretRequest.id
        : args.secretRequest,
    }

    return approve.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{secretRequest}', parsedArgs.secretRequest.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::approve
* @see app/Http/Controllers/Threads/ThreadSecretController.php:32
* @route '/threads/{thread}/secret-requests/{secretRequest}/approval'
*/
approve.post = (args: { thread: string | { public_id: string }, secretRequest: number | { id: number } } | [thread: string | { public_id: string }, secretRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: approve.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::look
* @see app/Http/Controllers/Threads/ThreadSecretController.php:81
* @route '/threads/{thread}/secret-requests/{secretRequest}/item'
*/
export const look = (args: { thread: string | { public_id: string }, secretRequest: number | { id: number } } | [thread: string | { public_id: string }, secretRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: look.url(args, options),
    method: 'post',
})

look.definition = {
    methods: ["post"],
    url: '/threads/{thread}/secret-requests/{secretRequest}/item',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::look
* @see app/Http/Controllers/Threads/ThreadSecretController.php:81
* @route '/threads/{thread}/secret-requests/{secretRequest}/item'
*/
look.url = (args: { thread: string | { public_id: string }, secretRequest: number | { id: number } } | [thread: string | { public_id: string }, secretRequest: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            secretRequest: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        secretRequest: typeof args.secretRequest === 'object'
        ? args.secretRequest.id
        : args.secretRequest,
    }

    return look.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{secretRequest}', parsedArgs.secretRequest.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::look
* @see app/Http/Controllers/Threads/ThreadSecretController.php:81
* @route '/threads/{thread}/secret-requests/{secretRequest}/item'
*/
look.post = (args: { thread: string | { public_id: string }, secretRequest: number | { id: number } } | [thread: string | { public_id: string }, secretRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: look.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::decline
* @see app/Http/Controllers/Threads/ThreadSecretController.php:66
* @route '/threads/{thread}/secret-requests/{secretRequest}'
*/
export const decline = (args: { thread: string | { public_id: string }, secretRequest: number | { id: number } } | [thread: string | { public_id: string }, secretRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: decline.url(args, options),
    method: 'delete',
})

decline.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/secret-requests/{secretRequest}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::decline
* @see app/Http/Controllers/Threads/ThreadSecretController.php:66
* @route '/threads/{thread}/secret-requests/{secretRequest}'
*/
decline.url = (args: { thread: string | { public_id: string }, secretRequest: number | { id: number } } | [thread: string | { public_id: string }, secretRequest: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            secretRequest: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        secretRequest: typeof args.secretRequest === 'object'
        ? args.secretRequest.id
        : args.secretRequest,
    }

    return decline.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{secretRequest}', parsedArgs.secretRequest.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::decline
* @see app/Http/Controllers/Threads/ThreadSecretController.php:66
* @route '/threads/{thread}/secret-requests/{secretRequest}'
*/
decline.delete = (args: { thread: string | { public_id: string }, secretRequest: number | { id: number } } | [thread: string | { public_id: string }, secretRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: decline.url(args, options),
    method: 'delete',
})

const secretRequests = {
    approve: Object.assign(approve, approve),
    look: Object.assign(look, look),
    decline: Object.assign(decline, decline),
}

export default secretRequests