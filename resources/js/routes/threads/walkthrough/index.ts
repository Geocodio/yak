import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::skipFilming
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:104
* @route '/threads/{thread}/walkthrough/skip-filming'
*/
export const skipFilming = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: skipFilming.url(args, options),
    method: 'post',
})

skipFilming.definition = {
    methods: ["post"],
    url: '/threads/{thread}/walkthrough/skip-filming',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::skipFilming
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:104
* @route '/threads/{thread}/walkthrough/skip-filming'
*/
skipFilming.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return skipFilming.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::skipFilming
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:104
* @route '/threads/{thread}/walkthrough/skip-filming'
*/
skipFilming.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: skipFilming.url(args, options),
    method: 'post',
})

const walkthrough = {
    skipFilming: Object.assign(skipFilming, skipFilming),
}

export default walkthrough