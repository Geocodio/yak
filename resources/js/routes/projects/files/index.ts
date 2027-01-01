import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Projects\ProjectFileController::store
* @see app/Http/Controllers/Projects/ProjectFileController.php:25
* @route '/projects/{project}/files'
*/
export const store = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/projects/{project}/files',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::store
* @see app/Http/Controllers/Projects/ProjectFileController.php:25
* @route '/projects/{project}/files'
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
* @see \App\Http\Controllers\Projects\ProjectFileController::store
* @see app/Http/Controllers/Projects/ProjectFileController.php:25
* @route '/projects/{project}/files'
*/
store.post = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::show
* @see app/Http/Controllers/Projects/ProjectFileController.php:46
* @route '/projects/{project}/files/{file}'
*/
export const show = (args: { project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/projects/{project}/files/{file}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::show
* @see app/Http/Controllers/Projects/ProjectFileController.php:46
* @route '/projects/{project}/files/{file}'
*/
show.url = (args: { project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            project: args[0],
            file: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        project: typeof args.project === 'object'
        ? args.project.public_id
        : args.project,
        file: typeof args.file === 'object'
        ? args.file.public_id
        : args.file,
    }

    return show.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace('{file}', parsedArgs.file.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::show
* @see app/Http/Controllers/Projects/ProjectFileController.php:46
* @route '/projects/{project}/files/{file}'
*/
show.get = (args: { project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::show
* @see app/Http/Controllers/Projects/ProjectFileController.php:46
* @route '/projects/{project}/files/{file}'
*/
show.head = (args: { project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::destroy
* @see app/Http/Controllers/Projects/ProjectFileController.php:69
* @route '/projects/{project}/files/{file}'
*/
export const destroy = (args: { project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/projects/{project}/files/{file}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::destroy
* @see app/Http/Controllers/Projects/ProjectFileController.php:69
* @route '/projects/{project}/files/{file}'
*/
destroy.url = (args: { project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            project: args[0],
            file: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        project: typeof args.project === 'object'
        ? args.project.public_id
        : args.project,
        file: typeof args.file === 'object'
        ? args.file.public_id
        : args.file,
    }

    return destroy.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace('{file}', parsedArgs.file.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::destroy
* @see app/Http/Controllers/Projects/ProjectFileController.php:69
* @route '/projects/{project}/files/{file}'
*/
destroy.delete = (args: { project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::restore
* @see app/Http/Controllers/Projects/ProjectFileController.php:77
* @route '/projects/{project}/files/{file}/restore'
*/
export const restore = (args: { project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restore.url(args, options),
    method: 'post',
})

restore.definition = {
    methods: ["post"],
    url: '/projects/{project}/files/{file}/restore',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::restore
* @see app/Http/Controllers/Projects/ProjectFileController.php:77
* @route '/projects/{project}/files/{file}/restore'
*/
restore.url = (args: { project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            project: args[0],
            file: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        project: typeof args.project === 'object'
        ? args.project.public_id
        : args.project,
        file: typeof args.file === 'object'
        ? args.file.public_id
        : args.file,
    }

    return restore.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace('{file}', parsedArgs.file.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectFileController::restore
* @see app/Http/Controllers/Projects/ProjectFileController.php:77
* @route '/projects/{project}/files/{file}/restore'
*/
restore.post = (args: { project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number }, file: string | number | { public_id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restore.url(args, options),
    method: 'post',
})

const files = {
    store: Object.assign(store, store),
    show: Object.assign(show, show),
    destroy: Object.assign(destroy, destroy),
    restore: Object.assign(restore, restore),
}

export default files