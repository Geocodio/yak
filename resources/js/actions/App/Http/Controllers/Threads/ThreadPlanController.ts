import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::start
* @see app/Http/Controllers/Threads/ThreadPlanController.php:24
* @route '/threads/{thread}/plan/start'
*/
export const start = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: start.url(args, options),
    method: 'post',
})

start.definition = {
    methods: ["post"],
    url: '/threads/{thread}/plan/start',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::start
* @see app/Http/Controllers/Threads/ThreadPlanController.php:24
* @route '/threads/{thread}/plan/start'
*/
start.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return start.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::start
* @see app/Http/Controllers/Threads/ThreadPlanController.php:24
* @route '/threads/{thread}/plan/start'
*/
start.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: start.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::updatePart
* @see app/Http/Controllers/Threads/ThreadPlanController.php:32
* @route '/threads/{thread}/plan/parts/{key}'
*/
export const updatePart = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: updatePart.url(args, options),
    method: 'patch',
})

updatePart.definition = {
    methods: ["patch"],
    url: '/threads/{thread}/plan/parts/{key}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::updatePart
* @see app/Http/Controllers/Threads/ThreadPlanController.php:32
* @route '/threads/{thread}/plan/parts/{key}'
*/
updatePart.url = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            key: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        key: args.key,
    }

    return updatePart.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{key}', parsedArgs.key.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::updatePart
* @see app/Http/Controllers/Threads/ThreadPlanController.php:32
* @route '/threads/{thread}/plan/parts/{key}'
*/
updatePart.patch = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: updatePart.url(args, options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::destroyPart
* @see app/Http/Controllers/Threads/ThreadPlanController.php:39
* @route '/threads/{thread}/plan/parts/{key}'
*/
export const destroyPart = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroyPart.url(args, options),
    method: 'delete',
})

destroyPart.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/plan/parts/{key}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::destroyPart
* @see app/Http/Controllers/Threads/ThreadPlanController.php:39
* @route '/threads/{thread}/plan/parts/{key}'
*/
destroyPart.url = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            key: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        key: args.key,
    }

    return destroyPart.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{key}', parsedArgs.key.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::destroyPart
* @see app/Http/Controllers/Threads/ThreadPlanController.php:39
* @route '/threads/{thread}/plan/parts/{key}'
*/
destroyPart.delete = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroyPart.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::retryPart
* @see app/Http/Controllers/Threads/ThreadPlanController.php:46
* @route '/threads/{thread}/plan/parts/{key}/retry'
*/
export const retryPart = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retryPart.url(args, options),
    method: 'post',
})

retryPart.definition = {
    methods: ["post"],
    url: '/threads/{thread}/plan/parts/{key}/retry',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::retryPart
* @see app/Http/Controllers/Threads/ThreadPlanController.php:46
* @route '/threads/{thread}/plan/parts/{key}/retry'
*/
retryPart.url = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            key: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        key: args.key,
    }

    return retryPart.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{key}', parsedArgs.key.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::retryPart
* @see app/Http/Controllers/Threads/ThreadPlanController.php:46
* @route '/threads/{thread}/plan/parts/{key}/retry'
*/
retryPart.post = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retryPart.url(args, options),
    method: 'post',
})

const ThreadPlanController = { start, updatePart, destroyPart, retryPart }

export default ThreadPlanController