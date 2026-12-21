import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadSettingsResetController::__invoke
* @see app/Http/Controllers/Threads/ThreadSettingsResetController.php:21
* @route '/threads/{thread}/settings/reset'
*/
const ThreadSettingsResetController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadSettingsResetController.url(args, options),
    method: 'post',
})

ThreadSettingsResetController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/settings/reset',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadSettingsResetController::__invoke
* @see app/Http/Controllers/Threads/ThreadSettingsResetController.php:21
* @route '/threads/{thread}/settings/reset'
*/
ThreadSettingsResetController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return ThreadSettingsResetController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadSettingsResetController::__invoke
* @see app/Http/Controllers/Threads/ThreadSettingsResetController.php:21
* @route '/threads/{thread}/settings/reset'
*/
ThreadSettingsResetController.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ThreadSettingsResetController.url(args, options),
    method: 'post',
})

export default ThreadSettingsResetController