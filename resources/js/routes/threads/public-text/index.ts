import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\Stack\PublicTextCheckController::send
* @see app/Http/Controllers/Threads/Stack/PublicTextCheckController.php:23
* @route '/threads/{thread}/public-text/{check}/send'
*/
export const send = (args: { thread: string | { public_id: string }, check: string | { public_id: string } } | [thread: string | { public_id: string }, check: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: send.url(args, options),
    method: 'post',
})

send.definition = {
    methods: ["post"],
    url: '/threads/{thread}/public-text/{check}/send',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\Stack\PublicTextCheckController::send
* @see app/Http/Controllers/Threads/Stack/PublicTextCheckController.php:23
* @route '/threads/{thread}/public-text/{check}/send'
*/
send.url = (args: { thread: string | { public_id: string }, check: string | { public_id: string } } | [thread: string | { public_id: string }, check: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            check: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        check: typeof args.check === 'object'
        ? args.check.public_id
        : args.check,
    }

    return send.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{check}', parsedArgs.check.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\Stack\PublicTextCheckController::send
* @see app/Http/Controllers/Threads/Stack/PublicTextCheckController.php:23
* @route '/threads/{thread}/public-text/{check}/send'
*/
send.post = (args: { thread: string | { public_id: string }, check: string | { public_id: string } } | [thread: string | { public_id: string }, check: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: send.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\Stack\PublicTextCheckController::leaveOut
* @see app/Http/Controllers/Threads/Stack/PublicTextCheckController.php:31
* @route '/threads/{thread}/public-text/{check}/leave-out'
*/
export const leaveOut = (args: { thread: string | { public_id: string }, check: string | { public_id: string } } | [thread: string | { public_id: string }, check: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: leaveOut.url(args, options),
    method: 'post',
})

leaveOut.definition = {
    methods: ["post"],
    url: '/threads/{thread}/public-text/{check}/leave-out',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\Stack\PublicTextCheckController::leaveOut
* @see app/Http/Controllers/Threads/Stack/PublicTextCheckController.php:31
* @route '/threads/{thread}/public-text/{check}/leave-out'
*/
leaveOut.url = (args: { thread: string | { public_id: string }, check: string | { public_id: string } } | [thread: string | { public_id: string }, check: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            check: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        check: typeof args.check === 'object'
        ? args.check.public_id
        : args.check,
    }

    return leaveOut.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{check}', parsedArgs.check.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\Stack\PublicTextCheckController::leaveOut
* @see app/Http/Controllers/Threads/Stack/PublicTextCheckController.php:31
* @route '/threads/{thread}/public-text/{check}/leave-out'
*/
leaveOut.post = (args: { thread: string | { public_id: string }, check: string | { public_id: string } } | [thread: string | { public_id: string }, check: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: leaveOut.url(args, options),
    method: 'post',
})

const publicText = {
    send: Object.assign(send, send),
    leaveOut: Object.assign(leaveOut, leaveOut),
}

export default publicText