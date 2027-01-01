import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Projects\ProjectStateController::close
* @see app/Http/Controllers/Projects/ProjectStateController.php:22
* @route '/projects/{project}/close'
*/
export const close = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: close.url(args, options),
    method: 'post',
})

close.definition = {
    methods: ["post"],
    url: '/projects/{project}/close',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::close
* @see app/Http/Controllers/Projects/ProjectStateController.php:22
* @route '/projects/{project}/close'
*/
close.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return close.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::close
* @see app/Http/Controllers/Projects/ProjectStateController.php:22
* @route '/projects/{project}/close'
*/
close.post = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: close.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::open
* @see app/Http/Controllers/Projects/ProjectStateController.php:33
* @route '/projects/{project}/open'
*/
export const open = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: open.url(args, options),
    method: 'post',
})

open.definition = {
    methods: ["post"],
    url: '/projects/{project}/open',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::open
* @see app/Http/Controllers/Projects/ProjectStateController.php:33
* @route '/projects/{project}/open'
*/
open.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return open.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::open
* @see app/Http/Controllers/Projects/ProjectStateController.php:33
* @route '/projects/{project}/open'
*/
open.post = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: open.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::undoOpen
* @see app/Http/Controllers/Projects/ProjectStateController.php:40
* @route '/projects/{project}/open/undo'
*/
export const undoOpen = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undoOpen.url(args, options),
    method: 'post',
})

undoOpen.definition = {
    methods: ["post"],
    url: '/projects/{project}/open/undo',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::undoOpen
* @see app/Http/Controllers/Projects/ProjectStateController.php:40
* @route '/projects/{project}/open/undo'
*/
undoOpen.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return undoOpen.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::undoOpen
* @see app/Http/Controllers/Projects/ProjectStateController.php:40
* @route '/projects/{project}/open/undo'
*/
undoOpen.post = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undoOpen.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::pin
* @see app/Http/Controllers/Projects/ProjectStateController.php:47
* @route '/projects/{project}/pin'
*/
export const pin = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: pin.url(args, options),
    method: 'put',
})

pin.definition = {
    methods: ["put"],
    url: '/projects/{project}/pin',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::pin
* @see app/Http/Controllers/Projects/ProjectStateController.php:47
* @route '/projects/{project}/pin'
*/
pin.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return pin.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::pin
* @see app/Http/Controllers/Projects/ProjectStateController.php:47
* @route '/projects/{project}/pin'
*/
pin.put = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: pin.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::unpin
* @see app/Http/Controllers/Projects/ProjectStateController.php:54
* @route '/projects/{project}/pin'
*/
export const unpin = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: unpin.url(args, options),
    method: 'delete',
})

unpin.definition = {
    methods: ["delete"],
    url: '/projects/{project}/pin',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::unpin
* @see app/Http/Controllers/Projects/ProjectStateController.php:54
* @route '/projects/{project}/pin'
*/
unpin.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return unpin.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectStateController::unpin
* @see app/Http/Controllers/Projects/ProjectStateController.php:54
* @route '/projects/{project}/pin'
*/
unpin.delete = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: unpin.url(args, options),
    method: 'delete',
})

const ProjectStateController = { close, open, undoOpen, pin, unpin }

export default ProjectStateController