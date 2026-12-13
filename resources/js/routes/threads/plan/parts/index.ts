import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::update
* @see app/Http/Controllers/Threads/ThreadPlanController.php:32
* @route '/threads/{thread}/plan/parts/{key}'
*/
export const update = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/threads/{thread}/plan/parts/{key}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::update
* @see app/Http/Controllers/Threads/ThreadPlanController.php:32
* @route '/threads/{thread}/plan/parts/{key}'
*/
update.url = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions) => {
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

    return update.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{key}', parsedArgs.key.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::update
* @see app/Http/Controllers/Threads/ThreadPlanController.php:32
* @route '/threads/{thread}/plan/parts/{key}'
*/
update.patch = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::destroy
* @see app/Http/Controllers/Threads/ThreadPlanController.php:39
* @route '/threads/{thread}/plan/parts/{key}'
*/
export const destroy = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/plan/parts/{key}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::destroy
* @see app/Http/Controllers/Threads/ThreadPlanController.php:39
* @route '/threads/{thread}/plan/parts/{key}'
*/
destroy.url = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions) => {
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

    return destroy.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{key}', parsedArgs.key.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::destroy
* @see app/Http/Controllers/Threads/ThreadPlanController.php:39
* @route '/threads/{thread}/plan/parts/{key}'
*/
destroy.delete = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::retry
* @see app/Http/Controllers/Threads/ThreadPlanController.php:46
* @route '/threads/{thread}/plan/parts/{key}/retry'
*/
export const retry = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(args, options),
    method: 'post',
})

retry.definition = {
    methods: ["post"],
    url: '/threads/{thread}/plan/parts/{key}/retry',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::retry
* @see app/Http/Controllers/Threads/ThreadPlanController.php:46
* @route '/threads/{thread}/plan/parts/{key}/retry'
*/
retry.url = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions) => {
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

    return retry.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{key}', parsedArgs.key.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadPlanController::retry
* @see app/Http/Controllers/Threads/ThreadPlanController.php:46
* @route '/threads/{thread}/plan/parts/{key}/retry'
*/
retry.post = (args: { thread: string | { public_id: string }, key: string | number } | [thread: string | { public_id: string }, key: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(args, options),
    method: 'post',
})

const parts = {
    update: Object.assign(update, update),
    destroy: Object.assign(destroy, destroy),
    retry: Object.assign(retry, retry),
}

export default parts