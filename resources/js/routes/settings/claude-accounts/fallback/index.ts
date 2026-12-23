import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::update
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:45
* @route '/settings/claude-accounts/fallback'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/settings/claude-accounts/fallback',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::update
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:45
* @route '/settings/claude-accounts/fallback'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ClaudeAccountRouteController::update
* @see app/Http/Controllers/Settings/ClaudeAccountRouteController.php:45
* @route '/settings/claude-accounts/fallback'
*/
update.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

const fallback = {
    update: Object.assign(update, update),
}

export default fallback