import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\ServerSettingsController::__invoke
* @see app/Http/Controllers/ServerSettingsController.php:15
* @route '/system/servers/{server}/settings'
*/
const ServerSettingsController = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ServerSettingsController.url(args, options),
    method: 'put',
})

ServerSettingsController.definition = {
    methods: ["put"],
    url: '/system/servers/{server}/settings',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\ServerSettingsController::__invoke
* @see app/Http/Controllers/ServerSettingsController.php:15
* @route '/system/servers/{server}/settings'
*/
ServerSettingsController.url = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions) => {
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

    return ServerSettingsController.definition.url
            .replace('{server}', parsedArgs.server.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ServerSettingsController::__invoke
* @see app/Http/Controllers/ServerSettingsController.php:15
* @route '/system/servers/{server}/settings'
*/
ServerSettingsController.put = (args: { server: string | number } | [server: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: ServerSettingsController.url(args, options),
    method: 'put',
})

export default ServerSettingsController