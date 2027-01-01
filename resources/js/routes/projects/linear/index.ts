import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::use
* @see app/Http/Controllers/Projects/ProjectLinearController.php:25
* @route '/projects/linear'
*/
export const use = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: use.url(options),
    method: 'post',
})

use.definition = {
    methods: ["post"],
    url: '/projects/linear',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::use
* @see app/Http/Controllers/Projects/ProjectLinearController.php:25
* @route '/projects/linear'
*/
use.url = (options?: RouteQueryOptions) => {
    return use.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::use
* @see app/Http/Controllers/Projects/ProjectLinearController.php:25
* @route '/projects/linear'
*/
use.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: use.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::retry
* @see app/Http/Controllers/Projects/ProjectLinearController.php:60
* @route '/projects/linear/retry'
*/
export const retry = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(options),
    method: 'post',
})

retry.definition = {
    methods: ["post"],
    url: '/projects/linear/retry',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::retry
* @see app/Http/Controllers/Projects/ProjectLinearController.php:60
* @route '/projects/linear/retry'
*/
retry.url = (options?: RouteQueryOptions) => {
    return retry.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::retry
* @see app/Http/Controllers/Projects/ProjectLinearController.php:60
* @route '/projects/linear/retry'
*/
retry.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::link
* @see app/Http/Controllers/Projects/ProjectLinearController.php:40
* @route '/projects/{project}/linear'
*/
export const link = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: link.url(args, options),
    method: 'put',
})

link.definition = {
    methods: ["put"],
    url: '/projects/{project}/linear',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::link
* @see app/Http/Controllers/Projects/ProjectLinearController.php:40
* @route '/projects/{project}/linear'
*/
link.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { project: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { project: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            project: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        project: typeof args.project === 'object'
        ? args.project.public_id
        : args.project,
    }

    return link.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::link
* @see app/Http/Controllers/Projects/ProjectLinearController.php:40
* @route '/projects/{project}/linear'
*/
link.put = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: link.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::unlink
* @see app/Http/Controllers/Projects/ProjectLinearController.php:52
* @route '/projects/{project}/linear'
*/
export const unlink = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: unlink.url(args, options),
    method: 'delete',
})

unlink.definition = {
    methods: ["delete"],
    url: '/projects/{project}/linear',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::unlink
* @see app/Http/Controllers/Projects/ProjectLinearController.php:52
* @route '/projects/{project}/linear'
*/
unlink.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { project: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { project: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            project: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        project: typeof args.project === 'object'
        ? args.project.public_id
        : args.project,
    }

    return unlink.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectLinearController::unlink
* @see app/Http/Controllers/Projects/ProjectLinearController.php:52
* @route '/projects/{project}/linear'
*/
unlink.delete = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: unlink.url(args, options),
    method: 'delete',
})

const linear = {
    use: Object.assign(use, use),
    retry: Object.assign(retry, retry),
    link: Object.assign(link, link),
    unlink: Object.assign(unlink, unlink),
}

export default linear