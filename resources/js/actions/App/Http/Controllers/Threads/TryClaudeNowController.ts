import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\TryClaudeNowController::__invoke
* @see app/Http/Controllers/Threads/TryClaudeNowController.php:14
* @route '/threads/{thread}/claude/try-now'
*/
const TryClaudeNowController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: TryClaudeNowController.url(args, options),
    method: 'post',
})

TryClaudeNowController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/claude/try-now',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\TryClaudeNowController::__invoke
* @see app/Http/Controllers/Threads/TryClaudeNowController.php:14
* @route '/threads/{thread}/claude/try-now'
*/
TryClaudeNowController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return TryClaudeNowController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\TryClaudeNowController::__invoke
* @see app/Http/Controllers/Threads/TryClaudeNowController.php:14
* @route '/threads/{thread}/claude/try-now'
*/
TryClaudeNowController.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: TryClaudeNowController.url(args, options),
    method: 'post',
})

export default TryClaudeNowController