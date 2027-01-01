import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\ServerSettingsController::__invoke
* @see app/Http/Controllers/ServerSettingsController.php:15
* @route '/system/servers/{server}/settings'
*/
export const update = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/system/servers/{server}/settings',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\ServerSettingsController::__invoke
* @see app/Http/Controllers/ServerSettingsController.php:15
* @route '/system/servers/{server}/settings'
*/
update.url = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { server: args }
    }

    if (Array.isArray(args)) {
        args = {
            server: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        server: args.server,
    }

    return update.definition.url
            .replace('{server}', parsedArgs.server.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ServerSettingsController::__invoke
* @see app/Http/Controllers/ServerSettingsController.php:15
* @route '/system/servers/{server}/settings'
*/
update.put = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

const settings = {
    update: Object.assign(update, update),
}

export default settings