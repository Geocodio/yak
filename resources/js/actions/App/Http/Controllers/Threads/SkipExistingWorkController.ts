import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\SkipExistingWorkController::__invoke
* @see app/Http/Controllers/Threads/SkipExistingWorkController.php:19
* @route '/threads/{thread}/continue-work/skip'
*/
const SkipExistingWorkController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: SkipExistingWorkController.url(args, options),
    method: 'post',
})

SkipExistingWorkController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/continue-work/skip',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\SkipExistingWorkController::__invoke
* @see app/Http/Controllers/Threads/SkipExistingWorkController.php:19
* @route '/threads/{thread}/continue-work/skip'
*/
SkipExistingWorkController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return SkipExistingWorkController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\SkipExistingWorkController::__invoke
* @see app/Http/Controllers/Threads/SkipExistingWorkController.php:19
* @route '/threads/{thread}/continue-work/skip'
*/
SkipExistingWorkController.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: SkipExistingWorkController.url(args, options),
    method: 'post',
})

export default SkipExistingWorkController