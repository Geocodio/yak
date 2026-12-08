import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadSharedFileController::__invoke
* @see app/Http/Controllers/Threads/ThreadSharedFileController.php:19
* @route '/threads/{thread}/files/{sharedFile}/team-share'
*/
const ThreadSharedFileController710695647f4774a9d76666147cb858d1 = (args: { thread: string | { public_id: string }, sharedFile: string | number } | [thread: string | { public_id: string }, sharedFile: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadSharedFileController710695647f4774a9d76666147cb858d1.url(args, options),
    method: 'put',
})

ThreadSharedFileController710695647f4774a9d76666147cb858d1.definition = {
    methods: ["put"],
    url: '/threads/{thread}/files/{sharedFile}/team-share',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\ThreadSharedFileController::__invoke
* @see app/Http/Controllers/Threads/ThreadSharedFileController.php:19
* @route '/threads/{thread}/files/{sharedFile}/team-share'
*/
ThreadSharedFileController710695647f4774a9d76666147cb858d1.url = (args: { thread: string | { public_id: string }, sharedFile: string | number } | [thread: string | { public_id: string }, sharedFile: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            sharedFile: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        sharedFile: args.sharedFile,
    }

    return ThreadSharedFileController710695647f4774a9d76666147cb858d1.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{sharedFile}', parsedArgs.sharedFile.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadSharedFileController::__invoke
* @see app/Http/Controllers/Threads/ThreadSharedFileController.php:19
* @route '/threads/{thread}/files/{sharedFile}/team-share'
*/
ThreadSharedFileController710695647f4774a9d76666147cb858d1.put = (args: { thread: string | { public_id: string }, sharedFile: string | number } | [thread: string | { public_id: string }, sharedFile: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadSharedFileController710695647f4774a9d76666147cb858d1.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Threads\ThreadSharedFileController::__invoke
* @see app/Http/Controllers/Threads/ThreadSharedFileController.php:19
* @route '/api/app/v1/threads/{thread}/files/{sharedFile}/team-share'
*/
const ThreadSharedFileControllere9b454bda0140d157f79813e6c190694 = (args: { thread: string | { public_id: string }, sharedFile: string | number } | [thread: string | { public_id: string }, sharedFile: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadSharedFileControllere9b454bda0140d157f79813e6c190694.url(args, options),
    method: 'put',
})

ThreadSharedFileControllere9b454bda0140d157f79813e6c190694.definition = {
    methods: ["put"],
    url: '/api/app/v1/threads/{thread}/files/{sharedFile}/team-share',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\ThreadSharedFileController::__invoke
* @see app/Http/Controllers/Threads/ThreadSharedFileController.php:19
* @route '/api/app/v1/threads/{thread}/files/{sharedFile}/team-share'
*/
ThreadSharedFileControllere9b454bda0140d157f79813e6c190694.url = (args: { thread: string | { public_id: string }, sharedFile: string | number } | [thread: string | { public_id: string }, sharedFile: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            sharedFile: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        sharedFile: args.sharedFile,
    }

    return ThreadSharedFileControllere9b454bda0140d157f79813e6c190694.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{sharedFile}', parsedArgs.sharedFile.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadSharedFileController::__invoke
* @see app/Http/Controllers/Threads/ThreadSharedFileController.php:19
* @route '/api/app/v1/threads/{thread}/files/{sharedFile}/team-share'
*/
ThreadSharedFileControllere9b454bda0140d157f79813e6c190694.put = (args: { thread: string | { public_id: string }, sharedFile: string | number } | [thread: string | { public_id: string }, sharedFile: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ThreadSharedFileControllere9b454bda0140d157f79813e6c190694.url(args, options),
    method: 'put',
})

/**
* Multiple routes resolve to \App\Http\Controllers\Threads\ThreadSharedFileController::ThreadSharedFileController, so this export is a
* dictionary keyed by URI rather than a callable. Call a specific route with `ThreadSharedFileController['<uri>'](...)`,
* or import the route by name from your generated `routes/` directory.
*/
const ThreadSharedFileController = {
    '/threads/{thread}/files/{sharedFile}/team-share': ThreadSharedFileController710695647f4774a9d76666147cb858d1,
    '/api/app/v1/threads/{thread}/files/{sharedFile}/team-share': ThreadSharedFileControllere9b454bda0140d157f79813e6c190694,
}

export default ThreadSharedFileController