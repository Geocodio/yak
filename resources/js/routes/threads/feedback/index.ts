import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::reply
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:31
* @route '/threads/{thread}/feedback/reply'
*/
export const reply = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reply.url(args, options),
    method: 'post',
})

reply.definition = {
    methods: ["post"],
    url: '/threads/{thread}/feedback/reply',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::reply
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:31
* @route '/threads/{thread}/feedback/reply'
*/
reply.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return reply.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::reply
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:31
* @route '/threads/{thread}/feedback/reply'
*/
reply.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reply.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::choose
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:40
* @route '/threads/{thread}/feedback/choose'
*/
export const choose = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: choose.url(args, options),
    method: 'post',
})

choose.definition = {
    methods: ["post"],
    url: '/threads/{thread}/feedback/choose',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::choose
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:40
* @route '/threads/{thread}/feedback/choose'
*/
choose.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return choose.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::choose
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:40
* @route '/threads/{thread}/feedback/choose'
*/
choose.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: choose.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::askAgain
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:49
* @route '/threads/{thread}/feedback/ask-again'
*/
export const askAgain = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: askAgain.url(args, options),
    method: 'post',
})

askAgain.definition = {
    methods: ["post"],
    url: '/threads/{thread}/feedback/ask-again',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::askAgain
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:49
* @route '/threads/{thread}/feedback/ask-again'
*/
askAgain.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return askAgain.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::askAgain
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:49
* @route '/threads/{thread}/feedback/ask-again'
*/
askAgain.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: askAgain.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::sync
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:67
* @route '/threads/{thread}/feedback/sync'
*/
export const sync = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: sync.url(args, options),
    method: 'post',
})

sync.definition = {
    methods: ["post"],
    url: '/threads/{thread}/feedback/sync',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::sync
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:67
* @route '/threads/{thread}/feedback/sync'
*/
sync.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return sync.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadFeedbackController::sync
* @see app/Http/Controllers/Threads/ThreadFeedbackController.php:67
* @route '/threads/{thread}/feedback/sync'
*/
sync.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: sync.url(args, options),
    method: 'post',
})

const feedback = {
    reply: Object.assign(reply, reply),
    choose: Object.assign(choose, choose),
    askAgain: Object.assign(askAgain, askAgain),
    sync: Object.assign(sync, sync),
}

export default feedback