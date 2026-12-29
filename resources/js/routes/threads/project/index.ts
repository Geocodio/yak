import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
import files from './files'
/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::update
* @see app/Http/Controllers/Projects/ThreadProjectController.php:38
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
* @see app/Http/Controllers/Projects/ThreadProjectController.php:38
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
* @see app/Http/Controllers/Projects/ThreadProjectController.php:38
* @route '/threads/{thread}/project'
*/
update.put = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::make
* @see app/Http/Controllers/Projects/ThreadProjectController.php:51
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
* @see app/Http/Controllers/Projects/ThreadProjectController.php:51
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
* @see app/Http/Controllers/Projects/ThreadProjectController.php:51
* @route '/threads/{thread}/project'
*/
make.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: make.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::linear
* @see app/Http/Controllers/Projects/ThreadProjectController.php:79
* @route '/threads/{thread}/project/linear'
*/
export const linear = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: linear.url(args, options),
    method: 'post',
})

linear.definition = {
    methods: ["post"],
    url: '/threads/{thread}/project/linear',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::linear
* @see app/Http/Controllers/Projects/ThreadProjectController.php:79
* @route '/threads/{thread}/project/linear'
*/
linear.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return linear.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ThreadProjectController::linear
* @see app/Http/Controllers/Projects/ThreadProjectController.php:79
* @route '/threads/{thread}/project/linear'
*/
linear.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: linear.url(args, options),
    method: 'post',
})

const project = {
    update: Object.assign(update, update),
    make: Object.assign(make, make),
    linear: Object.assign(linear, linear),
    files: Object.assign(files, files),
}

export default project