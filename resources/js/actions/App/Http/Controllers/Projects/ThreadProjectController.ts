import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::undo
* @see app/Http/Controllers/Projects/ThreadProjectController.php:112
* @route '/projects/moves/{move}/undo'
*/
export const undo = (args: { move: string | number | { public_id: string | number } } | [move: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undo.url(args, options),
    method: 'post',
})

undo.definition = {
    methods: ["post"],
    url: '/projects/moves/{move}/undo',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::undo
* @see app/Http/Controllers/Projects/ThreadProjectController.php:112
* @route '/projects/moves/{move}/undo'
*/
undo.url = (args: { move: string | number | { public_id: string | number } } | [move: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { move: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { move: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            move: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        move: typeof args.move === 'object'
        ? args.move.public_id
        : args.move,
    }

    return undo.definition.url
            .replace('{move}', parsedArgs.move.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::undo
* @see app/Http/Controllers/Projects/ThreadProjectController.php:112
* @route '/projects/moves/{move}/undo'
*/
undo.post = (args: { move: string | number | { public_id: string | number } } | [move: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undo.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::answer
* @see app/Http/Controllers/Projects/ThreadProjectController.php:101
* @route '/projects/moves/{move}/answer'
*/
export const answer = (args: { move: string | number | { public_id: string | number } } | [move: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: answer.url(args, options),
    method: 'post',
})

answer.definition = {
    methods: ["post"],
    url: '/projects/moves/{move}/answer',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::answer
* @see app/Http/Controllers/Projects/ThreadProjectController.php:101
* @route '/projects/moves/{move}/answer'
*/
answer.url = (args: { move: string | number | { public_id: string | number } } | [move: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { move: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { move: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            move: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        move: typeof args.move === 'object'
        ? args.move.public_id
        : args.move,
    }

    return answer.definition.url
            .replace('{move}', parsedArgs.move.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::answer
* @see app/Http/Controllers/Projects/ThreadProjectController.php:101
* @route '/projects/moves/{move}/answer'
*/
answer.post = (args: { move: string | number | { public_id: string | number } } | [move: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: answer.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::undoBatch
* @see app/Http/Controllers/Projects/ThreadProjectController.php:127
* @route '/projects/move-batches/{batch}/undo'
*/
export const undoBatch = (args: { batch: string | number } | [batch: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undoBatch.url(args, options),
    method: 'post',
})

undoBatch.definition = {
    methods: ["post"],
    url: '/projects/move-batches/{batch}/undo',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::undoBatch
* @see app/Http/Controllers/Projects/ThreadProjectController.php:127
* @route '/projects/move-batches/{batch}/undo'
*/
undoBatch.url = (args: { batch: string | number } | [batch: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { batch: args }
    }

    if (Array.isArray(args)) {
        args = {
            batch: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        batch: args.batch,
    }

    return undoBatch.definition.url
            .replace('{batch}', parsedArgs.batch.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::undoBatch
* @see app/Http/Controllers/Projects/ThreadProjectController.php:127
* @route '/projects/move-batches/{batch}/undo'
*/
undoBatch.post = (args: { batch: string | number } | [batch: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undoBatch.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::update
* @see app/Http/Controllers/Projects/ThreadProjectController.php:40
* @route '/threads/{thread}/project'
*/
export const update = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/threads/{thread}/project',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::update
* @see app/Http/Controllers/Projects/ThreadProjectController.php:40
* @route '/threads/{thread}/project'
*/
update.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return update.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::update
* @see app/Http/Controllers/Projects/ThreadProjectController.php:40
* @route '/threads/{thread}/project'
*/
update.put = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::make
* @see app/Http/Controllers/Projects/ThreadProjectController.php:59
* @route '/threads/{thread}/project'
*/
export const make = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: make.url(args, options),
    method: 'post',
})

make.definition = {
    methods: ["post"],
    url: '/threads/{thread}/project',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::make
* @see app/Http/Controllers/Projects/ThreadProjectController.php:59
* @route '/threads/{thread}/project'
*/
make.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return make.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::make
* @see app/Http/Controllers/Projects/ThreadProjectController.php:59
* @route '/threads/{thread}/project'
*/
make.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: make.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::useLinear
* @see app/Http/Controllers/Projects/ThreadProjectController.php:86
* @route '/threads/{thread}/project/linear'
*/
export const useLinear = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: useLinear.url(args, options),
    method: 'post',
})

useLinear.definition = {
    methods: ["post"],
    url: '/threads/{thread}/project/linear',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::useLinear
* @see app/Http/Controllers/Projects/ThreadProjectController.php:86
* @route '/threads/{thread}/project/linear'
*/
useLinear.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return useLinear.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::useLinear
* @see app/Http/Controllers/Projects/ThreadProjectController.php:86
* @route '/threads/{thread}/project/linear'
*/
useLinear.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: useLinear.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::deliverFiles
* @see app/Http/Controllers/Projects/ThreadProjectController.php:144
* @route '/threads/{thread}/project/files/retry'
*/
export const deliverFiles = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: deliverFiles.url(args, options),
    method: 'post',
})

deliverFiles.definition = {
    methods: ["post"],
    url: '/threads/{thread}/project/files/retry',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::deliverFiles
* @see app/Http/Controllers/Projects/ThreadProjectController.php:144
* @route '/threads/{thread}/project/files/retry'
*/
deliverFiles.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return deliverFiles.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::deliverFiles
* @see app/Http/Controllers/Projects/ThreadProjectController.php:144
* @route '/threads/{thread}/project/files/retry'
*/
deliverFiles.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: deliverFiles.url(args, options),
    method: 'post',
})

const ThreadProjectController = { undo, answer, undoBatch, update, make, useLinear, deliverFiles }

export default ThreadProjectController