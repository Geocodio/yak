import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\RebuildElsewhereController::__invoke
* @see app/Http/Controllers/Threads/RebuildElsewhereController.php:16
* @route '/threads/{thread}/rebuild-elsewhere'
*/
const RebuildElsewhereController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: RebuildElsewhereController.url(args, options),
    method: 'post',
})

RebuildElsewhereController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/rebuild-elsewhere',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\RebuildElsewhereController::__invoke
* @see app/Http/Controllers/Threads/RebuildElsewhereController.php:16
* @route '/threads/{thread}/rebuild-elsewhere'
*/
RebuildElsewhereController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return RebuildElsewhereController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\RebuildElsewhereController::__invoke
* @see app/Http/Controllers/Threads/RebuildElsewhereController.php:16
* @route '/threads/{thread}/rebuild-elsewhere'
*/
RebuildElsewhereController.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: RebuildElsewhereController.url(args, options),
    method: 'post',
})

export default RebuildElsewhereController