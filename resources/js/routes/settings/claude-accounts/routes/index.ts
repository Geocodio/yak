import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::update
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:25
* @route '/settings/claude-accounts/routes'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/settings/claude-accounts/routes',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::update
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:25
* @route '/settings/claude-accounts/routes'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::update
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:25
* @route '/settings/claude-accounts/routes'
*/
update.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

const routes = {
    update: Object.assign(update, update),
}

export default routes