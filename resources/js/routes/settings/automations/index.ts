import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\AutomationTeamSettingsController::show
* @see app/Http/Controllers/Settings/AutomationTeamSettingsController.php:21
* @route '/settings/automations'
*/
export const show = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/settings/automations',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\AutomationTeamSettingsController::show
* @see app/Http/Controllers/Settings/AutomationTeamSettingsController.php:21
* @route '/settings/automations'
*/
show.url = (options?: RouteQueryOptions) => {
    return show.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\AutomationTeamSettingsController::show
* @see app/Http/Controllers/Settings/AutomationTeamSettingsController.php:21
* @route '/settings/automations'
*/
show.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\AutomationTeamSettingsController::show
* @see app/Http/Controllers/Settings/AutomationTeamSettingsController.php:21
* @route '/settings/automations'
*/
show.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\AutomationTeamSettingsController::update
* @see app/Http/Controllers/Settings/AutomationTeamSettingsController.php:39
* @route '/settings/automations'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/settings/automations',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\AutomationTeamSettingsController::update
* @see app/Http/Controllers/Settings/AutomationTeamSettingsController.php:39
* @route '/settings/automations'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\AutomationTeamSettingsController::update
* @see app/Http/Controllers/Settings/AutomationTeamSettingsController.php:39
* @route '/settings/automations'
*/
update.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

const automations = {
    show: Object.assign(show, show),
    update: Object.assign(update, update),
}

export default automations