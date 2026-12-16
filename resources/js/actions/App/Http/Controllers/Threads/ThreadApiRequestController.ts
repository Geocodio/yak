import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::show
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:65
* @route '/threads/{thread}/api-requests/{apiRequest}'
*/
export const show = (args: { thread: string | { public_id: string }, apiRequest: string | { public_id: string } } | [thread: string | { public_id: string }, apiRequest: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/api-requests/{apiRequest}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::show
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:65
* @route '/threads/{thread}/api-requests/{apiRequest}'
*/
show.url = (args: { thread: string | { public_id: string }, apiRequest: string | { public_id: string } } | [thread: string | { public_id: string }, apiRequest: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            apiRequest: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        apiRequest: typeof args.apiRequest === 'object'
        ? args.apiRequest.public_id
        : args.apiRequest,
    }

    return show.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{apiRequest}', parsedArgs.apiRequest.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::show
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:65
* @route '/threads/{thread}/api-requests/{apiRequest}'
*/
show.get = (args: { thread: string | { public_id: string }, apiRequest: string | { public_id: string } } | [thread: string | { public_id: string }, apiRequest: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::show
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:65
* @route '/threads/{thread}/api-requests/{apiRequest}'
*/
show.head = (args: { thread: string | { public_id: string }, apiRequest: string | { public_id: string } } | [thread: string | { public_id: string }, apiRequest: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::update
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:72
* @route '/threads/{thread}/api-requests/{apiRequest}'
*/
export const update = (args: { thread: string | { public_id: string }, apiRequest: string | { public_id: string } } | [thread: string | { public_id: string }, apiRequest: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/threads/{thread}/api-requests/{apiRequest}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::update
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:72
* @route '/threads/{thread}/api-requests/{apiRequest}'
*/
update.url = (args: { thread: string | { public_id: string }, apiRequest: string | { public_id: string } } | [thread: string | { public_id: string }, apiRequest: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            apiRequest: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        apiRequest: typeof args.apiRequest === 'object'
        ? args.apiRequest.public_id
        : args.apiRequest,
    }

    return update.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{apiRequest}', parsedArgs.apiRequest.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::update
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:72
* @route '/threads/{thread}/api-requests/{apiRequest}'
*/
update.patch = (args: { thread: string | { public_id: string }, apiRequest: string | { public_id: string } } | [thread: string | { public_id: string }, apiRequest: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::destroy
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:81
* @route '/threads/{thread}/api-requests/{apiRequest}'
*/
export const destroy = (args: { thread: string | { public_id: string }, apiRequest: string | { public_id: string } } | [thread: string | { public_id: string }, apiRequest: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/api-requests/{apiRequest}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::destroy
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:81
* @route '/threads/{thread}/api-requests/{apiRequest}'
*/
destroy.url = (args: { thread: string | { public_id: string }, apiRequest: string | { public_id: string } } | [thread: string | { public_id: string }, apiRequest: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            apiRequest: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        apiRequest: typeof args.apiRequest === 'object'
        ? args.apiRequest.public_id
        : args.apiRequest,
    }

    return destroy.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{apiRequest}', parsedArgs.apiRequest.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::destroy
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:81
* @route '/threads/{thread}/api-requests/{apiRequest}'
*/
destroy.delete = (args: { thread: string | { public_id: string }, apiRequest: string | { public_id: string } } | [thread: string | { public_id: string }, apiRequest: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::index
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:26
* @route '/threads/{thread}/api-requests'
*/
export const index = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(args, options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/api-requests',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::index
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:26
* @route '/threads/{thread}/api-requests'
*/
index.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return index.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::index
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:26
* @route '/threads/{thread}/api-requests'
*/
index.get = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::index
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:26
* @route '/threads/{thread}/api-requests'
*/
index.head = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::missing
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:32
* @route '/threads/{thread}/api-requests-missing'
*/
export const missing = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: missing.url(args, options),
    method: 'get',
})

missing.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/api-requests-missing',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::missing
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:32
* @route '/threads/{thread}/api-requests-missing'
*/
missing.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return missing.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::missing
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:32
* @route '/threads/{thread}/api-requests-missing'
*/
missing.get = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: missing.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::missing
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:32
* @route '/threads/{thread}/api-requests-missing'
*/
missing.head = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: missing.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::store
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:40
* @route '/threads/{thread}/api-requests'
*/
export const store = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/threads/{thread}/api-requests',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::store
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:40
* @route '/threads/{thread}/api-requests'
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
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::store
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:40
* @route '/threads/{thread}/api-requests'
*/
store.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::endpoints
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:89
* @route '/threads/{thread}/api-endpoints'
*/
export const endpoints = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: endpoints.url(args, options),
    method: 'get',
})

endpoints.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/api-endpoints',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::endpoints
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:89
* @route '/threads/{thread}/api-endpoints'
*/
endpoints.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return endpoints.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::endpoints
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:89
* @route '/threads/{thread}/api-endpoints'
*/
endpoints.get = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: endpoints.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::endpoints
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:89
* @route '/threads/{thread}/api-endpoints'
*/
endpoints.head = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: endpoints.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::resetKeys
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:95
* @route '/threads/{thread}/api-test-keys/reset'
*/
export const resetKeys = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: resetKeys.url(args, options),
    method: 'post',
})

resetKeys.definition = {
    methods: ["post"],
    url: '/threads/{thread}/api-test-keys/reset',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::resetKeys
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:95
* @route '/threads/{thread}/api-test-keys/reset'
*/
resetKeys.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return resetKeys.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadApiRequestController::resetKeys
* @see app/Http/Controllers/Threads/ThreadApiRequestController.php:95
* @route '/threads/{thread}/api-test-keys/reset'
*/
resetKeys.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: resetKeys.url(args, options),
    method: 'post',
})

const ThreadApiRequestController = { show, update, destroy, index, missing, store, endpoints, resetKeys }

export default ThreadApiRequestController