import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::store
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:25
* @route '/projects/{project}/decisions'
*/
export const store = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/projects/{project}/decisions',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::store
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:25
* @route '/projects/{project}/decisions'
*/
store.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return store.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::store
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:25
* @route '/projects/{project}/decisions'
*/
store.post = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::destroy
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:60
* @route '/projects/{project}/decisions/{decision}'
*/
export const destroy = (args: { project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/projects/{project}/decisions/{decision}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::destroy
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:60
* @route '/projects/{project}/decisions/{decision}'
*/
destroy.url = (args: { project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            project: args[0],
            decision: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        project: typeof args.project === 'object'
        ? args.project.public_id
        : args.project,
        decision: typeof args.decision === 'object'
        ? args.decision.public_id
        : args.decision,
    }

    return destroy.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace('{decision}', parsedArgs.decision.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::destroy
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:60
* @route '/projects/{project}/decisions/{decision}'
*/
destroy.delete = (args: { project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::undo
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:68
* @route '/projects/{project}/decisions/{decision}/undo'
*/
export const undo = (args: { project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undo.url(args, options),
    method: 'post',
})

undo.definition = {
    methods: ["post"],
    url: '/projects/{project}/decisions/{decision}/undo',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::undo
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:68
* @route '/projects/{project}/decisions/{decision}/undo'
*/
undo.url = (args: { project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            project: args[0],
            decision: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        project: typeof args.project === 'object'
        ? args.project.public_id
        : args.project,
        decision: typeof args.decision === 'object'
        ? args.decision.public_id
        : args.decision,
    }

    return undo.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace('{decision}', parsedArgs.decision.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::undo
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:68
* @route '/projects/{project}/decisions/{decision}/undo'
*/
undo.post = (args: { project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undo.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::restore
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:75
* @route '/projects/{project}/decisions/{decision}/restore'
*/
export const restore = (args: { project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restore.url(args, options),
    method: 'post',
})

restore.definition = {
    methods: ["post"],
    url: '/projects/{project}/decisions/{decision}/restore',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::restore
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:75
* @route '/projects/{project}/decisions/{decision}/restore'
*/
restore.url = (args: { project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            project: args[0],
            decision: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        project: typeof args.project === 'object'
        ? args.project.public_id
        : args.project,
        decision: typeof args.decision === 'object'
        ? args.decision.public_id
        : args.decision,
    }

    return restore.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace('{decision}', parsedArgs.decision.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectDecisionController::restore
* @see app/Http/Controllers/Projects/ProjectDecisionController.php:75
* @route '/projects/{project}/decisions/{decision}/restore'
*/
restore.post = (args: { project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, decision: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restore.url(args, options),
    method: 'post',
})

const decisions = {
    store: Object.assign(store, store),
    destroy: Object.assign(destroy, destroy),
    undo: Object.assign(undo, undo),
    restore: Object.assign(restore, restore),
}

export default decisions