import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadDraftController::__invoke
* @see app/Http/Controllers/Threads/ThreadDraftController.php:17
* @route '/threads/{thread}/draft'
*/
const ThreadDraftController4baa3b9dd9321585de0830ed8b74711f = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadDraftController4baa3b9dd9321585de0830ed8b74711f.url(args, options),
    method: 'put',
})

ThreadDraftController4baa3b9dd9321585de0830ed8b74711f.definition = {
    methods: ["put"],
    url: '/threads/{thread}/draft',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\ThreadDraftController::__invoke
* @see app/Http/Controllers/Threads/ThreadDraftController.php:17
* @route '/threads/{thread}/draft'
*/
ThreadDraftController4baa3b9dd9321585de0830ed8b74711f.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return ThreadDraftController4baa3b9dd9321585de0830ed8b74711f.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadDraftController::__invoke
* @see app/Http/Controllers/Threads/ThreadDraftController.php:17
* @route '/threads/{thread}/draft'
*/
ThreadDraftController4baa3b9dd9321585de0830ed8b74711f.put = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadDraftController4baa3b9dd9321585de0830ed8b74711f.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Threads\ThreadDraftController::__invoke
* @see app/Http/Controllers/Threads/ThreadDraftController.php:17
* @route '/api/app/v1/threads/{thread}/draft'
*/
const ThreadDraftControllercf5058e1ca64196d053a486a04cc8209 = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadDraftControllercf5058e1ca64196d053a486a04cc8209.url(args, options),
    method: 'put',
})

ThreadDraftControllercf5058e1ca64196d053a486a04cc8209.definition = {
    methods: ["put"],
    url: '/api/app/v1/threads/{thread}/draft',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\ThreadDraftController::__invoke
* @see app/Http/Controllers/Threads/ThreadDraftController.php:17
* @route '/api/app/v1/threads/{thread}/draft'
*/
ThreadDraftControllercf5058e1ca64196d053a486a04cc8209.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return ThreadDraftControllercf5058e1ca64196d053a486a04cc8209.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadDraftController::__invoke
* @see app/Http/Controllers/Threads/ThreadDraftController.php:17
* @route '/api/app/v1/threads/{thread}/draft'
*/
ThreadDraftControllercf5058e1ca64196d053a486a04cc8209.put = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadDraftControllercf5058e1ca64196d053a486a04cc8209.url(args, options),
    method: 'put',
})

/**
* Multiple routes resolve to \App\Http\Controllers\Threads\ThreadDraftController::ThreadDraftController, so this export is a
* dictionary keyed by URI rather than a callable. Call a specific route with `ThreadDraftController['<uri>'](...)`,
* or import the route by name from your generated `routes/` directory.
*/
const ThreadDraftController = {
    '/threads/{thread}/draft': ThreadDraftController4baa3b9dd9321585de0830ed8b74711f,
    '/api/app/v1/threads/{thread}/draft': ThreadDraftControllercf5058e1ca64196d053a486a04cc8209,
}

export default ThreadDraftController