import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\AgentsMdController::edit
* @see app/Http/Controllers/Settings/AgentsMdController.php:17
* @route '/settings/agents-md'
*/
export const edit = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: edit.url(options),
    method: 'get',
})

edit.definition = {
    methods: ["get","head"],
    url: '/settings/agents-md',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\AgentsMdController::edit
* @see app/Http/Controllers/Settings/AgentsMdController.php:17
* @route '/settings/agents-md'
*/
edit.url = (options?: RouteQueryOptions) => {
    return edit.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\AgentsMdController::edit
* @see app/Http/Controllers/Settings/AgentsMdController.php:17
* @route '/settings/agents-md'
*/
edit.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: edit.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\AgentsMdController::edit
* @see app/Http/Controllers/Settings/AgentsMdController.php:17
* @route '/settings/agents-md'
*/
edit.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: edit.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\AgentsMdController::update
* @see app/Http/Controllers/Settings/AgentsMdController.php:24
* @route '/settings/agents-md/{scope}'
*/
export const update = (args: { scope: string | number } | [scope: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/settings/agents-md/{scope}',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\AgentsMdController::update
* @see app/Http/Controllers/Settings/AgentsMdController.php:24
* @route '/settings/agents-md/{scope}'
*/
update.url = (args: { scope: string | number } | [scope: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { scope: args }
    }

    if (Array.isArray(args)) {
        args = {
            scope: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        scope: args.scope,
    }

    return update.definition.url
            .replace('{scope}', parsedArgs.scope.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\AgentsMdController::update
* @see app/Http/Controllers/Settings/AgentsMdController.php:24
* @route '/settings/agents-md/{scope}'
*/
update.put = (args: { scope: string | number } | [scope: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

const AgentsMdController = { edit, update }

export default AgentsMdController