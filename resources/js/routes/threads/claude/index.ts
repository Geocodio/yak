import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\TryClaudeNowController::__invoke
* @see app/Http/Controllers/Threads/TryClaudeNowController.php:14
* @route '/threads/{thread}/claude/try-now'
*/
export const tryNow = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: tryNow.url(args, options),
    method: 'post',
})

tryNow.definition = {
    methods: ["post"],
    url: '/threads/{thread}/claude/try-now',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\TryClaudeNowController::__invoke
* @see app/Http/Controllers/Threads/TryClaudeNowController.php:14
* @route '/threads/{thread}/claude/try-now'
*/
tryNow.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return tryNow.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\TryClaudeNowController::__invoke
* @see app/Http/Controllers/Threads/TryClaudeNowController.php:14
* @route '/threads/{thread}/claude/try-now'
*/
tryNow.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: tryNow.url(args, options),
    method: 'post',
})

const claude = {
    tryNow: Object.assign(tryNow, tryNow),
}

export default claude