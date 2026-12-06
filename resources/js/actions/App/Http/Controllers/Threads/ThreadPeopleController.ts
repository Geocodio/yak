import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadPeopleController::__invoke
* @see app/Http/Controllers/Threads/ThreadPeopleController.php:14
* @route '/threads/{thread}/people'
*/
const ThreadPeopleController = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: ThreadPeopleController.url(args, options),
    method: 'get',
})

ThreadPeopleController.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/people',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadPeopleController::__invoke
* @see app/Http/Controllers/Threads/ThreadPeopleController.php:14
* @route '/threads/{thread}/people'
*/
ThreadPeopleController.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return ThreadPeopleController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadPeopleController::__invoke
* @see app/Http/Controllers/Threads/ThreadPeopleController.php:14
* @route '/threads/{thread}/people'
*/
ThreadPeopleController.get = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: ThreadPeopleController.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadPeopleController::__invoke
* @see app/Http/Controllers/Threads/ThreadPeopleController.php:14
* @route '/threads/{thread}/people'
*/
ThreadPeopleController.head = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: ThreadPeopleController.url(args, options),
    method: 'head',
})

export default ThreadPeopleController