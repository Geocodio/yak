import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
import armedMerge from './armed-merge'
/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestsShowController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/PullRequestsShowController.php:17
* @route '/threads/{thread}/pull-requests'
*/
export const show = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/pull-requests',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestsShowController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/PullRequestsShowController.php:17
* @route '/threads/{thread}/pull-requests'
*/
show.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return show.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestsShowController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/PullRequestsShowController.php:17
* @route '/threads/{thread}/pull-requests'
*/
show.get = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestsShowController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/PullRequestsShowController.php:17
* @route '/threads/{thread}/pull-requests'
*/
show.head = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\MergeOrderController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/MergeOrderController.php:17
* @route '/threads/{thread}/pull-requests/order'
*/
export const order = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: order.url(args, options),
    method: 'put',
})

order.definition = {
    methods: ["put"],
    url: '/threads/{thread}/pull-requests/order',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\MergeOrderController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/MergeOrderController.php:17
* @route '/threads/{thread}/pull-requests/order'
*/
order.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return order.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\MergeOrderController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/MergeOrderController.php:17
* @route '/threads/{thread}/pull-requests/order'
*/
order.put = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: order.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\MarkReviewedController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/MarkReviewedController.php:19
* @route '/threads/{thread}/pull-requests/{number}/mark-reviewed'
*/
export const markReviewed = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: markReviewed.url(args, options),
    method: 'post',
})

markReviewed.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/{number}/mark-reviewed',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\MarkReviewedController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/MarkReviewedController.php:19
* @route '/threads/{thread}/pull-requests/{number}/mark-reviewed'
*/
markReviewed.url = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        number: args.number,
    }

    return markReviewed.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\MarkReviewedController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/MarkReviewedController.php:19
* @route '/threads/{thread}/pull-requests/{number}/mark-reviewed'
*/
markReviewed.post = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: markReviewed.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\AskToFixController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/AskToFixController.php:19
* @route '/threads/{thread}/pull-requests/{repository}/fix'
*/
export const fix = (args: { thread: string | { public_id: string }, repository: string | number } | [thread: string | { public_id: string }, repository: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: fix.url(args, options),
    method: 'post',
})

fix.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/{repository}/fix',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\AskToFixController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/AskToFixController.php:19
* @route '/threads/{thread}/pull-requests/{repository}/fix'
*/
fix.url = (args: { thread: string | { public_id: string }, repository: string | number } | [thread: string | { public_id: string }, repository: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            repository: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        repository: args.repository,
    }

    return fix.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\AskToFixController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/AskToFixController.php:19
* @route '/threads/{thread}/pull-requests/{repository}/fix'
*/
fix.post = (args: { thread: string | { public_id: string }, repository: string | number } | [thread: string | { public_id: string }, repository: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: fix.url(args, options),
    method: 'post',
})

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
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:73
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
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:73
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
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:73
* @route '/threads/{thread}/pull-requests/{row}/draft'
*/
draft.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: draft.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::ready
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:78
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
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:78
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
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:78
* @route '/threads/{thread}/pull-requests/{row}/ready'
*/
ready.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ready.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::updateBranch
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:83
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
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:83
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
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:83
* @route '/threads/{thread}/pull-requests/{row}/update-branch'
*/
updateBranch.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: updateBranch.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\PullRequests\PullRequestActionsController::requestReview
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:88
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
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:88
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
* @see app/Http/Controllers/Threads/PullRequests/PullRequestActionsController.php:88
* @route '/threads/{thread}/pull-requests/{row}/request-review'
*/
requestReview.post = (args: { thread: string | { public_id: string }, row: string | number } | [thread: string | { public_id: string }, row: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: requestReview.url(args, options),
    method: 'post',
})

const pullRequests = {
    show: Object.assign(show, show),
    order: Object.assign(order, order),
    markReviewed: Object.assign(markReviewed, markReviewed),
    fix: Object.assign(fix, fix),
    mergeAll: Object.assign(mergeAll, mergeAll),
    merge: Object.assign(merge, merge),
    draft: Object.assign(draft, draft),
    ready: Object.assign(ready, ready),
    updateBranch: Object.assign(updateBranch, updateBranch),
    requestReview: Object.assign(requestReview, requestReview),
    armedMerge: Object.assign(armedMerge, armedMerge),
}

export default pullRequests