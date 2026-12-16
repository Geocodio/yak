import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::mergeAll
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:47
* @route '/threads/{thread}/pull-requests/merge-all'
*/
export const mergeAll = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: mergeAll.url(args, options),
    method: 'post',
})

mergeAll.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/merge-all',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::mergeAll
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:47
* @route '/threads/{thread}/pull-requests/merge-all'
*/
mergeAll.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return mergeAll.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::mergeAll
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:47
* @route '/threads/{thread}/pull-requests/merge-all'
*/
mergeAll.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: mergeAll.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::merge
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:31
* @route '/threads/{thread}/pull-requests/{row}/merge'
*/
export const merge = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: merge.url(args, options),
    method: 'post',
})

merge.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/{row}/merge',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::merge
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:31
* @route '/threads/{thread}/pull-requests/{row}/merge'
*/
merge.url = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            row: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        row: args.row,
    }

    return merge.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{row}', parsedArgs.row.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::merge
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:31
* @route '/threads/{thread}/pull-requests/{row}/merge'
*/
merge.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: merge.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::draft
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:75
* @route '/threads/{thread}/pull-requests/{row}/draft'
*/
export const draft = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: draft.url(args, options),
    method: 'post',
})

draft.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/{row}/draft',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::draft
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:75
* @route '/threads/{thread}/pull-requests/{row}/draft'
*/
draft.url = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            row: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        row: args.row,
    }

    return draft.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{row}', parsedArgs.row.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::draft
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:75
* @route '/threads/{thread}/pull-requests/{row}/draft'
*/
draft.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: draft.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::ready
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:80
* @route '/threads/{thread}/pull-requests/{row}/ready'
*/
export const ready = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ready.url(args, options),
    method: 'post',
})

ready.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/{row}/ready',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::ready
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:80
* @route '/threads/{thread}/pull-requests/{row}/ready'
*/
ready.url = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            row: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        row: args.row,
    }

    return ready.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{row}', parsedArgs.row.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::ready
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:80
* @route '/threads/{thread}/pull-requests/{row}/ready'
*/
ready.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ready.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::updateBranch
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:85
* @route '/threads/{thread}/pull-requests/{row}/update-branch'
*/
export const updateBranch = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: updateBranch.url(args, options),
    method: 'post',
})

updateBranch.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/{row}/update-branch',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::updateBranch
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:85
* @route '/threads/{thread}/pull-requests/{row}/update-branch'
*/
updateBranch.url = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            row: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        row: args.row,
    }

    return updateBranch.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{row}', parsedArgs.row.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::updateBranch
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:85
* @route '/threads/{thread}/pull-requests/{row}/update-branch'
*/
updateBranch.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: updateBranch.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::requestReview
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:90
* @route '/threads/{thread}/pull-requests/{row}/request-review'
*/
export const requestReview = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: requestReview.url(args, options),
    method: 'post',
})

requestReview.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/{row}/request-review',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::requestReview
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:90
* @route '/threads/{thread}/pull-requests/{row}/request-review'
*/
requestReview.url = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            row: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        row: args.row,
    }

    return requestReview.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{row}', parsedArgs.row.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::requestReview
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:90
* @route '/threads/{thread}/pull-requests/{row}/request-review'
*/
requestReview.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: requestReview.url(args, options),
    method: 'post',
})

const PullRequestActionsController = { mergeAll, merge, draft, ready, updateBranch, requestReview }

export default PullRequestActionsController