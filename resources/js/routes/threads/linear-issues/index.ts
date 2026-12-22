import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::search
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:44
* @route '/threads/{thread}/linear-issues/search'
*/
export const search = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: search.url(args, options),
    method: 'get',
})

search.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/linear-issues/search',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::search
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:44
* @route '/threads/{thread}/linear-issues/search'
*/
search.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return search.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::search
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:44
* @route '/threads/{thread}/linear-issues/search'
*/
search.get = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: search.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::search
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:44
* @route '/threads/{thread}/linear-issues/search'
*/
search.head = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: search.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::preview
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:66
* @route '/threads/{thread}/linear-issues/{identifier}/preview'
*/
export const preview = (args: { thread: string | { public_id: string }, identifier: string | number } | [thread: string | { public_id: string }, identifier: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: preview.url(args, options),
    method: 'get',
})

preview.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/linear-issues/{identifier}/preview',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::preview
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:66
* @route '/threads/{thread}/linear-issues/{identifier}/preview'
*/
preview.url = (args: { thread: string | { public_id: string }, identifier: string | number } | [thread: string | { public_id: string }, identifier: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            identifier: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        identifier: args.identifier,
    }

    return preview.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{identifier}', parsedArgs.identifier.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::preview
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:66
* @route '/threads/{thread}/linear-issues/{identifier}/preview'
*/
preview.get = (args: { thread: string | { public_id: string }, identifier: string | number } | [thread: string | { public_id: string }, identifier: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: preview.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::preview
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:66
* @route '/threads/{thread}/linear-issues/{identifier}/preview'
*/
preview.head = (args: { thread: string | { public_id: string }, identifier: string | number } | [thread: string | { public_id: string }, identifier: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: preview.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::store
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:81
* @route '/threads/{thread}/linear-issues'
*/
export const store = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/threads/{thread}/linear-issues',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::store
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:81
* @route '/threads/{thread}/linear-issues'
*/
store.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return store.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::store
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:81
* @route '/threads/{thread}/linear-issues'
*/
store.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::create
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:101
* @route '/threads/{thread}/linear-issues/create'
*/
export const create = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: create.url(args, options),
    method: 'post',
})

create.definition = {
    methods: ["post"],
    url: '/threads/{thread}/linear-issues/create',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::create
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:101
* @route '/threads/{thread}/linear-issues/create'
*/
create.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return create.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::create
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:101
* @route '/threads/{thread}/linear-issues/create'
*/
create.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: create.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::destroy
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:91
* @route '/threads/{thread}/linear-issues/{row}'
*/
export const destroy = (args: { thread: string | { public_id: string }, row: number | { id: number } } | [thread: string | { public_id: string }, row: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/linear-issues/{row}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::destroy
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:91
* @route '/threads/{thread}/linear-issues/{row}'
*/
destroy.url = (args: { thread: string | { public_id: string }, row: number | { id: number } } | [thread: string | { public_id: string }, row: number | { id: number } ], options?: RouteQueryOptions) => {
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
        row: typeof args.row === 'object'
        ? args.row.id
        : args.row,
    }

    return destroy.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{row}', parsedArgs.row.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::destroy
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:91
* @route '/threads/{thread}/linear-issues/{row}'
*/
destroy.delete = (args: { thread: string | { public_id: string }, row: number | { id: number } } | [thread: string | { public_id: string }, row: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::answer
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:119
* @route '/threads/{thread}/linear-issues/{row}/answer'
*/
export const answer = (args: { thread: string | { public_id: string }, row: number | { id: number } } | [thread: string | { public_id: string }, row: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: answer.url(args, options),
    method: 'post',
})

answer.definition = {
    methods: ["post"],
    url: '/threads/{thread}/linear-issues/{row}/answer',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::answer
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:119
* @route '/threads/{thread}/linear-issues/{row}/answer'
*/
answer.url = (args: { thread: string | { public_id: string }, row: number | { id: number } } | [thread: string | { public_id: string }, row: number | { id: number } ], options?: RouteQueryOptions) => {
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
        row: typeof args.row === 'object'
        ? args.row.id
        : args.row,
    }

    return answer.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{row}', parsedArgs.row.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadLinearIssueController::answer
* @see app/Http/Controllers/Threads/ThreadLinearIssueController.php:119
* @route '/threads/{thread}/linear-issues/{row}/answer'
*/
answer.post = (args: { thread: string | { public_id: string }, row: number | { id: number } } | [thread: string | { public_id: string }, row: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: answer.url(args, options),
    method: 'post',
})

const linearIssues = {
    search: Object.assign(search, search),
    preview: Object.assign(preview, preview),
    store: Object.assign(store, store),
    create: Object.assign(create, create),
    destroy: Object.assign(destroy, destroy),
    answer: Object.assign(answer, answer),
}

export default linearIssues