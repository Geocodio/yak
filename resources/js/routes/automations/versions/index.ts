import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationVersionController::index
* @see app/Http/Controllers/Automations/AutomationVersionController.php:19
* @route '/automations/{automation}/versions'
*/
export const index = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(args, options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/automations/{automation}/versions',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Automations\AutomationVersionController::index
* @see app/Http/Controllers/Automations/AutomationVersionController.php:19
* @route '/automations/{automation}/versions'
*/
index.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return index.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationVersionController::index
* @see app/Http/Controllers/Automations/AutomationVersionController.php:19
* @route '/automations/{automation}/versions'
*/
index.get = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Automations\AutomationVersionController::index
* @see app/Http/Controllers/Automations/AutomationVersionController.php:19
* @route '/automations/{automation}/versions'
*/
index.head = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Automations\AutomationVersionController::restore
* @see app/Http/Controllers/Automations/AutomationVersionController.php:26
* @route '/automations/{automation}/versions/{version}/restore'
*/
export const restore = (args: { automation: string | { public_id: string }, version: number | { id: number } } | [automation: string | { public_id: string }, version: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restore.url(args, options),
    method: 'post',
})

restore.definition = {
    methods: ["post"],
    url: '/automations/{automation}/versions/{version}/restore',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationVersionController::restore
* @see app/Http/Controllers/Automations/AutomationVersionController.php:26
* @route '/automations/{automation}/versions/{version}/restore'
*/
restore.url = (args: { automation: string | { public_id: string }, version: number | { id: number } } | [automation: string | { public_id: string }, version: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            automation: args[0],
            version: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
        version: typeof args.version === 'object'
        ? args.version.id
        : args.version,
    }

    return restore.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace('{version}', parsedArgs.version.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationVersionController::restore
* @see app/Http/Controllers/Automations/AutomationVersionController.php:26
* @route '/automations/{automation}/versions/{version}/restore'
*/
restore.post = (args: { automation: string | { public_id: string }, version: number | { id: number } } | [automation: string | { public_id: string }, version: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restore.url(args, options),
    method: 'post',
})

const versions = {
    index: Object.assign(index, index),
    restore: Object.assign(restore, restore),
}

export default versions