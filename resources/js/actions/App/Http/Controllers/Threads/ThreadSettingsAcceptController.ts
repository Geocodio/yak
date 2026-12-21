import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadSettingsAcceptController::__invoke
* @see app/Http/Controllers/Threads/ThreadSettingsAcceptController.php:22
* @route '/threads/{thread}/settings/accept'
*/
const ThreadSettingsAcceptController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadSettingsAcceptController.url(args, options),
    method: 'post',
})

ThreadSettingsAcceptController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/settings/accept',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadSettingsAcceptController::__invoke
* @see app/Http/Controllers/Threads/ThreadSettingsAcceptController.php:22
* @route '/threads/{thread}/settings/accept'
*/
ThreadSettingsAcceptController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return ThreadSettingsAcceptController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadSettingsAcceptController::__invoke
* @see app/Http/Controllers/Threads/ThreadSettingsAcceptController.php:22
* @route '/threads/{thread}/settings/accept'
*/
ThreadSettingsAcceptController.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadSettingsAcceptController.url(args, options),
    method: 'post',
})

export default ThreadSettingsAcceptController