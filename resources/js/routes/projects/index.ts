import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../wayfinder'
import linear from './linear'
import moves from './moves'
import openF2f3f6 from './open'
import files from './files'
import decisions from './decisions'
/**
* @see \App\Http\Controllers\Projects\ProjectController::index
* @see app/Http/Controllers/Projects/ProjectController.php:24
* @route '/projects'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/projects',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Projects\ProjectController::index
* @see app/Http/Controllers/Projects/ProjectController.php:24
* @route '/projects'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectController::index
* @see app/Http/Controllers/Projects/ProjectController.php:24
* @route '/projects'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Projects\ProjectController::index
* @see app/Http/Controllers/Projects/ProjectController.php:24
* @route '/projects'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Projects\ProjectController::list
* @see app/Http/Controllers/Projects/ProjectController.php:30
* @route '/projects/list'
*/
export const list = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: list.url(options),
    method: 'get',
})

list.definition = {
    methods: ["get","head"],
    url: '/projects/list',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Projects\ProjectController::list
* @see app/Http/Controllers/Projects/ProjectController.php:30
* @route '/projects/list'
*/
list.url = (options?: RouteQueryOptions) => {
    return list.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectController::list
* @see app/Http/Controllers/Projects/ProjectController.php:30
* @route '/projects/list'
*/
list.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: list.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Projects\ProjectController::list
* @see app/Http/Controllers/Projects/ProjectController.php:30
* @route '/projects/list'
*/
list.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: list.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Projects\ProjectController::store
* @see app/Http/Controllers/Projects/ProjectController.php:40
* @route '/projects'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/projects',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectController::store
* @see app/Http/Controllers/Projects/ProjectController.php:40
* @route '/projects'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectController::store
* @see app/Http/Controllers/Projects/ProjectController.php:40
* @route '/projects'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Projects\ProjectController::show
* @see app/Http/Controllers/Projects/ProjectController.php:35
* @route '/projects/{project}'
*/
export const show = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/projects/{project}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Projects\ProjectController::show
* @see app/Http/Controllers/Projects/ProjectController.php:35
* @route '/projects/{project}'
*/
show.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return show.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectController::show
* @see app/Http/Controllers/Projects/ProjectController.php:35
* @route '/projects/{project}'
*/
show.get = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Projects\ProjectController::show
* @see app/Http/Controllers/Projects/ProjectController.php:35
* @route '/projects/{project}'
*/
show.head = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Projects\ProjectController::update
* @see app/Http/Controllers/Projects/ProjectController.php:45
* @route '/projects/{project}'
*/
export const update = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/projects/{project}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Projects\ProjectController::update
* @see app/Http/Controllers/Projects/ProjectController.php:45
* @route '/projects/{project}'
*/
update.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return update.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectController::update
* @see app/Http/Controllers/Projects/ProjectController.php:45
* @route '/projects/{project}'
*/
update.patch = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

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

/**
* @see \App\Http\Controllers\Projects\ProjectRoadmapController::__invoke
* @see app/Http/Controllers/Projects/ProjectRoadmapController.php:39
* @route '/projects/{project}/roadmap'
*/
export const roadmap = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: roadmap.url(args, options),
    method: 'post',
})

roadmap.definition = {
    methods: ["post"],
    url: '/projects/{project}/roadmap',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectRoadmapController::__invoke
* @see app/Http/Controllers/Projects/ProjectRoadmapController.php:39
* @route '/projects/{project}/roadmap'
*/
roadmap.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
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

    return roadmap.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectRoadmapController::__invoke
* @see app/Http/Controllers/Projects/ProjectRoadmapController.php:39
* @route '/projects/{project}/roadmap'
*/
roadmap.post = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: roadmap.url(args, options),
    method: 'post',
})

const projects = {
    index: Object.assign(index, index),
    list: Object.assign(list, list),
    store: Object.assign(store, store),
    linear: Object.assign(linear, linear),
    moves: Object.assign(moves, moves),
    show: Object.assign(show, show),
    update: Object.assign(update, update),
    close: Object.assign(close, close),
    open: Object.assign(open, openF2f3f6),
    pin: Object.assign(pin, pin),
    unpin: Object.assign(unpin, unpin),
    roadmap: Object.assign(roadmap, roadmap),
    files: Object.assign(files, files),
    decisions: Object.assign(decisions, decisions),
}

export default projects