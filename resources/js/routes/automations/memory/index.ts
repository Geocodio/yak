import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationMemoryController::show
* @see app/Http/Controllers/Automations/AutomationMemoryController.php:19
* @route '/automations/{automation}/memory/{repository}'
*/
export const show = (args: { automation: string | { public_id: string }, repository: string | number } | [automation: string | { public_id: string }, repository: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/automations/{automation}/memory/{repository}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Automations\AutomationMemoryController::show
* @see app/Http/Controllers/Automations/AutomationMemoryController.php:19
* @route '/automations/{automation}/memory/{repository}'
*/
show.url = (args: { automation: string | { public_id: string }, repository: string | number } | [automation: string | { public_id: string }, repository: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            automation: args[0],
            repository: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
        repository: args.repository,
    }

    return show.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationMemoryController::show
* @see app/Http/Controllers/Automations/AutomationMemoryController.php:19
* @route '/automations/{automation}/memory/{repository}'
*/
show.get = (args: { automation: string | { public_id: string }, repository: string | number } | [automation: string | { public_id: string }, repository: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Automations\AutomationMemoryController::show
* @see app/Http/Controllers/Automations/AutomationMemoryController.php:19
* @route '/automations/{automation}/memory/{repository}'
*/
show.head = (args: { automation: string | { public_id: string }, repository: string | number } | [automation: string | { public_id: string }, repository: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Automations\AutomationMemoryController::update
* @see app/Http/Controllers/Automations/AutomationMemoryController.php:26
* @route '/automations/{automation}/memory/{repository}'
*/
export const update = (args: { automation: string | { public_id: string }, repository: string | number } | [automation: string | { public_id: string }, repository: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/automations/{automation}/memory/{repository}',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Automations\AutomationMemoryController::update
* @see app/Http/Controllers/Automations/AutomationMemoryController.php:26
* @route '/automations/{automation}/memory/{repository}'
*/
update.url = (args: { automation: string | { public_id: string }, repository: string | number } | [automation: string | { public_id: string }, repository: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            automation: args[0],
            repository: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
        repository: args.repository,
    }

    return update.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationMemoryController::update
* @see app/Http/Controllers/Automations/AutomationMemoryController.php:26
* @route '/automations/{automation}/memory/{repository}'
*/
update.put = (args: { automation: string | { public_id: string }, repository: string | number } | [automation: string | { public_id: string }, repository: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Automations\AutomationMemoryController::restore
* @see app/Http/Controllers/Automations/AutomationMemoryController.php:33
* @route '/automations/{automation}/memory/{repository}/{memoryVersion}/restore'
*/
export const restore = (args: { automation: string | { public_id: string }, repository: string | number, memoryVersion: number | { id: number } } | [automation: string | { public_id: string }, repository: string | number, memoryVersion: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restore.url(args, options),
    method: 'post',
})

restore.definition = {
    methods: ["post"],
    url: '/automations/{automation}/memory/{repository}/{memoryVersion}/restore',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationMemoryController::restore
* @see app/Http/Controllers/Automations/AutomationMemoryController.php:33
* @route '/automations/{automation}/memory/{repository}/{memoryVersion}/restore'
*/
restore.url = (args: { automation: string | { public_id: string }, repository: string | number, memoryVersion: number | { id: number } } | [automation: string | { public_id: string }, repository: string | number, memoryVersion: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            automation: args[0],
            repository: args[1],
            memoryVersion: args[2],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
        repository: args.repository,
        memoryVersion: typeof args.memoryVersion === 'object'
        ? args.memoryVersion.id
        : args.memoryVersion,
    }

    return restore.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace('{repository}', parsedArgs.repository.toString())
            .replace('{memoryVersion}', parsedArgs.memoryVersion.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationMemoryController::restore
* @see app/Http/Controllers/Automations/AutomationMemoryController.php:33
* @route '/automations/{automation}/memory/{repository}/{memoryVersion}/restore'
*/
restore.post = (args: { automation: string | { public_id: string }, repository: string | number, memoryVersion: number | { id: number } } | [automation: string | { public_id: string }, repository: string | number, memoryVersion: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restore.url(args, options),
    method: 'post',
})

const memory = {
    show: Object.assign(show, show),
    update: Object.assign(update, update),
    restore: Object.assign(restore, restore),
}

export default memory