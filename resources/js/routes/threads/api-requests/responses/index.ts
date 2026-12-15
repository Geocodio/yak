import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadApiResponseController::show
* @see app/Http/Controllers/Threads/ThreadApiResponseController.php:14
* @route '/threads/{thread}/api-responses/{apiResponse}'
*/
export const show = (args: { thread: string | { public_id: string }, apiResponse: string | { public_id: string } } | [thread: string | { public_id: string }, apiResponse: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/api-responses/{apiResponse}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadApiResponseController::show
* @see app/Http/Controllers/Threads/ThreadApiResponseController.php:14
* @route '/threads/{thread}/api-responses/{apiResponse}'
*/
show.url = (args: { thread: string | { public_id: string }, apiResponse: string | { public_id: string } } | [thread: string | { public_id: string }, apiResponse: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            apiResponse: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        apiResponse: typeof args.apiResponse === 'object'
        ? args.apiResponse.public_id
        : args.apiResponse,
    }

    return show.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{apiResponse}', parsedArgs.apiResponse.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadApiResponseController::show
* @see app/Http/Controllers/Threads/ThreadApiResponseController.php:14
* @route '/threads/{thread}/api-responses/{apiResponse}'
*/
show.get = (args: { thread: string | { public_id: string }, apiResponse: string | { public_id: string } } | [thread: string | { public_id: string }, apiResponse: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiResponseController::show
* @see app/Http/Controllers/Threads/ThreadApiResponseController.php:14
* @route '/threads/{thread}/api-responses/{apiResponse}'
*/
show.head = (args: { thread: string | { public_id: string }, apiResponse: string | { public_id: string } } | [thread: string | { public_id: string }, apiResponse: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiResponseController::cancel
* @see app/Http/Controllers/Threads/ThreadApiResponseController.php:20
* @route '/threads/{thread}/api-responses/{apiResponse}/cancel'
*/
export const cancel = (args: { thread: string | { public_id: string }, apiResponse: string | { public_id: string } } | [thread: string | { public_id: string }, apiResponse: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: cancel.url(args, options),
    method: 'post',
})

cancel.definition = {
    methods: ["post"],
    url: '/threads/{thread}/api-responses/{apiResponse}/cancel',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadApiResponseController::cancel
* @see app/Http/Controllers/Threads/ThreadApiResponseController.php:20
* @route '/threads/{thread}/api-responses/{apiResponse}/cancel'
*/
cancel.url = (args: { thread: string | { public_id: string }, apiResponse: string | { public_id: string } } | [thread: string | { public_id: string }, apiResponse: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            apiResponse: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        apiResponse: typeof args.apiResponse === 'object'
        ? args.apiResponse.public_id
        : args.apiResponse,
    }

    return cancel.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{apiResponse}', parsedArgs.apiResponse.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadApiResponseController::cancel
* @see app/Http/Controllers/Threads/ThreadApiResponseController.php:20
* @route '/threads/{thread}/api-responses/{apiResponse}/cancel'
*/
cancel.post = (args: { thread: string | { public_id: string }, apiResponse: string | { public_id: string } } | [thread: string | { public_id: string }, apiResponse: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: cancel.url(args, options),
    method: 'post',
})

const responses = {
    show: Object.assign(show, show),
    cancel: Object.assign(cancel, cancel),
}

export default responses