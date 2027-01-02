import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadCiRerunController::__invoke
* @see app/Http/Controllers/Threads/ThreadCiRerunController.php:21
* @route '/threads/{thread}/ci/rerun'
*/
export const rerun = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rerun.url(args, options),
    method: 'post',
})

rerun.definition = {
    methods: ["post"],
    url: '/threads/{thread}/ci/rerun',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadCiRerunController::__invoke
* @see app/Http/Controllers/Threads/ThreadCiRerunController.php:21
* @route '/threads/{thread}/ci/rerun'
*/
rerun.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return rerun.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadCiRerunController::__invoke
* @see app/Http/Controllers/Threads/ThreadCiRerunController.php:21
* @route '/threads/{thread}/ci/rerun'
*/
rerun.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rerun.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadBranchSyncController::__invoke
* @see app/Http/Controllers/Threads/ThreadBranchSyncController.php:19
* @route '/threads/{thread}/ci/sync-branch'
*/
export const syncBranch = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: syncBranch.url(args, options),
    method: 'post',
})

syncBranch.definition = {
    methods: ["post"],
    url: '/threads/{thread}/ci/sync-branch',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadBranchSyncController::__invoke
* @see app/Http/Controllers/Threads/ThreadBranchSyncController.php:19
* @route '/threads/{thread}/ci/sync-branch'
*/
syncBranch.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return syncBranch.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadBranchSyncController::__invoke
* @see app/Http/Controllers/Threads/ThreadBranchSyncController.php:19
* @route '/threads/{thread}/ci/sync-branch'
*/
syncBranch.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: syncBranch.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadCiRefreshController::__invoke
* @see app/Http/Controllers/Threads/ThreadCiRefreshController.php:15
* @route '/threads/{thread}/ci/refresh'
*/
export const refresh = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: refresh.url(args, options),
    method: 'post',
})

refresh.definition = {
    methods: ["post"],
    url: '/threads/{thread}/ci/refresh',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadCiRefreshController::__invoke
* @see app/Http/Controllers/Threads/ThreadCiRefreshController.php:15
* @route '/threads/{thread}/ci/refresh'
*/
refresh.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return refresh.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadCiRefreshController::__invoke
* @see app/Http/Controllers/Threads/ThreadCiRefreshController.php:15
* @route '/threads/{thread}/ci/refresh'
*/
refresh.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: refresh.url(args, options),
    method: 'post',
})

const ci = {
    rerun: Object.assign(rerun, rerun),
    syncBranch: Object.assign(syncBranch, syncBranch),
    refresh: Object.assign(refresh, refresh),
}

export default ci