import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadConnectionRequestController::decide
* @see app/Http/Controllers/Threads/ThreadConnectionRequestController.php:19
* @route '/threads/{thread}/connection-requests/{connectionRequest}'
*/
export const decide = (args: { thread: string | { public_id: string }, connectionRequest: number | { id: number } } | [thread: string | { public_id: string }, connectionRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: decide.url(args, options),
    method: 'post',
})

decide.definition = {
    methods: ["post"],
    url: '/threads/{thread}/connection-requests/{connectionRequest}',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadConnectionRequestController::decide
* @see app/Http/Controllers/Threads/ThreadConnectionRequestController.php:19
* @route '/threads/{thread}/connection-requests/{connectionRequest}'
*/
decide.url = (args: { thread: string | { public_id: string }, connectionRequest: number | { id: number } } | [thread: string | { public_id: string }, connectionRequest: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            connectionRequest: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        connectionRequest: typeof args.connectionRequest === 'object'
        ? args.connectionRequest.id
        : args.connectionRequest,
    }

    return decide.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{connectionRequest}', parsedArgs.connectionRequest.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadConnectionRequestController::decide
* @see app/Http/Controllers/Threads/ThreadConnectionRequestController.php:19
* @route '/threads/{thread}/connection-requests/{connectionRequest}'
*/
decide.post = (args: { thread: string | { public_id: string }, connectionRequest: number | { id: number } } | [thread: string | { public_id: string }, connectionRequest: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: decide.url(args, options),
    method: 'post',
})

const connectionRequests = {
    decide: Object.assign(decide, decide),
}

export default connectionRequests