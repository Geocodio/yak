import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\LookController::update
* @see app/Http/Controllers/Settings/LookController.php:30
* @route '/settings/look'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/settings/look',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\LookController::update
* @see app/Http/Controllers/Settings/LookController.php:30
* @route '/settings/look'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\LookController::update
* @see app/Http/Controllers/Settings/LookController.php:30
* @route '/settings/look'
*/
update.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Settings\LookController::reset
* @see app/Http/Controllers/Settings/LookController.php:38
* @route '/settings/look'
*/
export const reset = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: reset.url(options),
    method: 'delete',
})

reset.definition = {
    methods: ["delete"],
    url: '/settings/look',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Settings\LookController::reset
* @see app/Http/Controllers/Settings/LookController.php:38
* @route '/settings/look'
*/
reset.url = (options?: RouteQueryOptions) => {
    return reset.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\LookController::reset
* @see app/Http/Controllers/Settings/LookController.php:38
* @route '/settings/look'
*/
reset.delete = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: reset.url(options),
    method: 'delete',
})

const look = {
    update: Object.assign(update, update),
    reset: Object.assign(reset, reset),
}

export default look