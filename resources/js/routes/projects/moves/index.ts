import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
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

const moves = {
    undo: Object.assign(undo, undo),
    answer: Object.assign(answer, answer),
    undoBatch: Object.assign(undoBatch, undoBatch),
}

export default moves