import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../wayfinder'
import builtIn from './built-in'
import memory from './memory'
import drafts from './drafts'
import versions from './versions'
import effects from './effects'
import suggestions from './suggestions'
import setup from './setup'
import proposal from './proposal'
import digest from './digest'
/**
* @see \App\Http\Controllers\Automations\AutomationListController::index
* @see app/Http/Controllers/Automations/AutomationListController.php:28
* @route '/automations'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/automations',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Automations\AutomationListController::index
* @see app/Http/Controllers/Automations/AutomationListController.php:28
* @route '/automations'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationListController::index
* @see app/Http/Controllers/Automations/AutomationListController.php:28
* @route '/automations'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Automations\AutomationListController::index
* @see app/Http/Controllers/Automations/AutomationListController.php:28
* @route '/automations'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Automations\AutomationController::store
* @see app/Http/Controllers/Automations/AutomationController.php:35
* @route '/automations'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/automations',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationController::store
* @see app/Http/Controllers/Automations/AutomationController.php:35
* @route '/automations'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationController::store
* @see app/Http/Controllers/Automations/AutomationController.php:35
* @route '/automations'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Automations\AutomationController::update
* @see app/Http/Controllers/Automations/AutomationController.php:61
* @route '/automations/{automation}'
*/
export const update = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/automations/{automation}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Automations\AutomationController::update
* @see app/Http/Controllers/Automations/AutomationController.php:61
* @route '/automations/{automation}'
*/
update.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { automation: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { automation: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            automation: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
    }

    return update.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationController::update
* @see app/Http/Controllers/Automations/AutomationController.php:61
* @route '/automations/{automation}'
*/
update.patch = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Automations\AutomationController::destroy
* @see app/Http/Controllers/Automations/AutomationController.php:69
* @route '/automations/{automation}'
*/
export const destroy = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/automations/{automation}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Automations\AutomationController::destroy
* @see app/Http/Controllers/Automations/AutomationController.php:69
* @route '/automations/{automation}'
*/
destroy.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { automation: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { automation: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            automation: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
    }

    return destroy.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationController::destroy
* @see app/Http/Controllers/Automations/AutomationController.php:69
* @route '/automations/{automation}'
*/
destroy.delete = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Automations\AutomationController::toggle
* @see app/Http/Controllers/Automations/AutomationController.php:79
* @route '/automations/{automation}/toggle'
*/
export const toggle = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: toggle.url(args, options),
    method: 'post',
})

toggle.definition = {
    methods: ["post"],
    url: '/automations/{automation}/toggle',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationController::toggle
* @see app/Http/Controllers/Automations/AutomationController.php:79
* @route '/automations/{automation}/toggle'
*/
toggle.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { automation: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { automation: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            automation: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
    }

    return toggle.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationController::toggle
* @see app/Http/Controllers/Automations/AutomationController.php:79
* @route '/automations/{automation}/toggle'
*/
toggle.post = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: toggle.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Automations\AutomationController::runNow
* @see app/Http/Controllers/Automations/AutomationController.php:117
* @route '/automations/{automation}/run-now'
*/
export const runNow = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: runNow.url(args, options),
    method: 'post',
})

runNow.definition = {
    methods: ["post"],
    url: '/automations/{automation}/run-now',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationController::runNow
* @see app/Http/Controllers/Automations/AutomationController.php:117
* @route '/automations/{automation}/run-now'
*/
runNow.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { automation: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { automation: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            automation: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
    }

    return runNow.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationController::runNow
* @see app/Http/Controllers/Automations/AutomationController.php:117
* @route '/automations/{automation}/run-now'
*/
runNow.post = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: runNow.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Automations\AutomationController::runs
* @see app/Http/Controllers/Automations/AutomationController.php:139
* @route '/automations/{automation}/runs'
*/
export const runs = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: runs.url(args, options),
    method: 'get',
})

runs.definition = {
    methods: ["get","head"],
    url: '/automations/{automation}/runs',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Automations\AutomationController::runs
* @see app/Http/Controllers/Automations/AutomationController.php:139
* @route '/automations/{automation}/runs'
*/
runs.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { automation: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { automation: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            automation: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
    }

    return runs.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationController::runs
* @see app/Http/Controllers/Automations/AutomationController.php:139
* @route '/automations/{automation}/runs'
*/
runs.get = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: runs.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Automations\AutomationController::runs
* @see app/Http/Controllers/Automations/AutomationController.php:139
* @route '/automations/{automation}/runs'
*/
runs.head = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: runs.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Automations\AutomationPageController::show
* @see app/Http/Controllers/Automations/AutomationPageController.php:22
* @route '/automations/{automation}'
*/
export const show = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/automations/{automation}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Automations\AutomationPageController::show
* @see app/Http/Controllers/Automations/AutomationPageController.php:22
* @route '/automations/{automation}'
*/
show.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { automation: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { automation: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            automation: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
    }

    return show.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationPageController::show
* @see app/Http/Controllers/Automations/AutomationPageController.php:22
* @route '/automations/{automation}'
*/
show.get = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Automations\AutomationPageController::show
* @see app/Http/Controllers/Automations/AutomationPageController.php:22
* @route '/automations/{automation}'
*/
show.head = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Automations\AutomationAdoptController::__invoke
* @see app/Http/Controllers/Automations/AutomationAdoptController.php:20
* @route '/automations/{automation}/adopt'
*/
export const adopt = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: adopt.url(args, options),
    method: 'post',
})

adopt.definition = {
    methods: ["post"],
    url: '/automations/{automation}/adopt',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationAdoptController::__invoke
* @see app/Http/Controllers/Automations/AutomationAdoptController.php:20
* @route '/automations/{automation}/adopt'
*/
adopt.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { automation: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { automation: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            automation: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
    }

    return adopt.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationAdoptController::__invoke
* @see app/Http/Controllers/Automations/AutomationAdoptController.php:20
* @route '/automations/{automation}/adopt'
*/
adopt.post = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: adopt.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Automations\AutomationResetController::__invoke
* @see app/Http/Controllers/Automations/AutomationResetController.php:23
* @route '/automations/{automation}/reset'
*/
export const reset = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reset.url(args, options),
    method: 'post',
})

reset.definition = {
    methods: ["post"],
    url: '/automations/{automation}/reset',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationResetController::__invoke
* @see app/Http/Controllers/Automations/AutomationResetController.php:23
* @route '/automations/{automation}/reset'
*/
reset.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { automation: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { automation: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            automation: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
    }

    return reset.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationResetController::__invoke
* @see app/Http/Controllers/Automations/AutomationResetController.php:23
* @route '/automations/{automation}/reset'
*/
reset.post = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reset.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Automations\AutomationDuplicateController::__invoke
* @see app/Http/Controllers/Automations/AutomationDuplicateController.php:24
* @route '/automations/{automation}/duplicate'
*/
export const duplicate = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: duplicate.url(args, options),
    method: 'post',
})

duplicate.definition = {
    methods: ["post"],
    url: '/automations/{automation}/duplicate',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationDuplicateController::__invoke
* @see app/Http/Controllers/Automations/AutomationDuplicateController.php:24
* @route '/automations/{automation}/duplicate'
*/
duplicate.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { automation: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { automation: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            automation: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
    }

    return duplicate.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationDuplicateController::__invoke
* @see app/Http/Controllers/Automations/AutomationDuplicateController.php:24
* @route '/automations/{automation}/duplicate'
*/
duplicate.post = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: duplicate.url(args, options),
    method: 'post',
})

const automations = {
    index: Object.assign(index, index),
    store: Object.assign(store, store),
    builtIn: Object.assign(builtIn, builtIn),
    update: Object.assign(update, update),
    destroy: Object.assign(destroy, destroy),
    toggle: Object.assign(toggle, toggle),
    runNow: Object.assign(runNow, runNow),
    runs: Object.assign(runs, runs),
    show: Object.assign(show, show),
    memory: Object.assign(memory, memory),
    drafts: Object.assign(drafts, drafts),
    adopt: Object.assign(adopt, adopt),
    versions: Object.assign(versions, versions),
    effects: Object.assign(effects, effects),
    suggestions: Object.assign(suggestions, suggestions),
    setup: Object.assign(setup, setup),
    proposal: Object.assign(proposal, proposal),
    reset: Object.assign(reset, reset),
    duplicate: Object.assign(duplicate, duplicate),
    digest: Object.assign(digest, digest),
}

export default automations