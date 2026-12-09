import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::store
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:27
* @route '/threads/{thread}/decisions'
*/
export const store = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/threads/{thread}/decisions',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::store
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:27
* @route '/threads/{thread}/decisions'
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
* @see \App\Http\Controllers\Threads\ThreadDecisionController::store
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:27
* @route '/threads/{thread}/decisions'
*/
store.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::choose
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:36
* @route '/threads/{thread}/decisions/{decision}/choice'
*/
export const choose = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: choose.url(args, options),
    method: 'post',
})

choose.definition = {
    methods: ["post"],
    url: '/threads/{thread}/decisions/{decision}/choice',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::choose
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:36
* @route '/threads/{thread}/decisions/{decision}/choice'
*/
choose.url = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            decision: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        decision: typeof args.decision === 'object'
        ? args.decision.id
        : args.decision,
    }

    return choose.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{decision}', parsedArgs.decision.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::choose
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:36
* @route '/threads/{thread}/decisions/{decision}/choice'
*/
choose.post = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: choose.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::prefer
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:54
* @route '/threads/{thread}/decisions/{decision}/preference'
*/
export const prefer = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: prefer.url(args, options),
    method: 'put',
})

prefer.definition = {
    methods: ["put"],
    url: '/threads/{thread}/decisions/{decision}/preference',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::prefer
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:54
* @route '/threads/{thread}/decisions/{decision}/preference'
*/
prefer.url = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            decision: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        decision: typeof args.decision === 'object'
        ? args.decision.id
        : args.decision,
    }

    return prefer.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{decision}', parsedArgs.decision.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::prefer
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:54
* @route '/threads/{thread}/decisions/{decision}/preference'
*/
prefer.put = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: prefer.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::withdraw
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:45
* @route '/threads/{thread}/decisions/{decision}/withdrawal'
*/
export const withdraw = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: withdraw.url(args, options),
    method: 'post',
})

withdraw.definition = {
    methods: ["post"],
    url: '/threads/{thread}/decisions/{decision}/withdrawal',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::withdraw
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:45
* @route '/threads/{thread}/decisions/{decision}/withdrawal'
*/
withdraw.url = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            decision: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        decision: typeof args.decision === 'object'
        ? args.decision.id
        : args.decision,
    }

    return withdraw.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{decision}', parsedArgs.decision.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::withdraw
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:45
* @route '/threads/{thread}/decisions/{decision}/withdrawal'
*/
withdraw.post = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: withdraw.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::pick
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:64
* @route '/threads/{thread}/decisions/{decision}/pick'
*/
export const pick = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: pick.url(args, options),
    method: 'post',
})

pick.definition = {
    methods: ["post"],
    url: '/threads/{thread}/decisions/{decision}/pick',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::pick
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:64
* @route '/threads/{thread}/decisions/{decision}/pick'
*/
pick.url = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            decision: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        decision: typeof args.decision === 'object'
        ? args.decision.id
        : args.decision,
    }

    return pick.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{decision}', parsedArgs.decision.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadDecisionController::pick
* @see app/Http/Controllers/Threads/ThreadDecisionController.php:64
* @route '/threads/{thread}/decisions/{decision}/pick'
*/
pick.post = (args: { thread: string | { public_id: string }, decision: number | { id: number } } | [thread: string | { public_id: string }, decision: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: pick.url(args, options),
    method: 'post',
})

const decisions = {
    store: Object.assign(store, store),
    choose: Object.assign(choose, choose),
    prefer: Object.assign(prefer, prefer),
    withdraw: Object.assign(withdraw, withdraw),
    pick: Object.assign(pick, pick),
}

export default decisions