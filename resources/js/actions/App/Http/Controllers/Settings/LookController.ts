import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\LookController::edit
* @see app/Http/Controllers/Settings/LookController.php:21
* @route '/settings/look'
*/
export const edit = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: edit.url(options),
    method: 'get',
})

edit.definition = {
    methods: ["get","head"],
    url: '/settings/look',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\LookController::edit
* @see app/Http/Controllers/Settings/LookController.php:21
* @route '/settings/look'
*/
edit.url = (options?: RouteQueryOptions) => {
    return edit.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\LookController::edit
* @see app/Http/Controllers/Settings/LookController.php:21
* @route '/settings/look'
*/
edit.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: edit.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\LookController::edit
* @see app/Http/Controllers/Settings/LookController.php:21
* @route '/settings/look'
*/
edit.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: edit.url(options),
    method: 'head',
})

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
* @see \App\Http\Controllers\Settings\LookController::destroy
* @see app/Http/Controllers/Settings/LookController.php:38
* @route '/settings/look'
*/
export const destroy = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/settings/look',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Settings\LookController::destroy
* @see app/Http/Controllers/Settings/LookController.php:38
* @route '/settings/look'
*/
destroy.url = (options?: RouteQueryOptions) => {
    return destroy.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\LookController::destroy
* @see app/Http/Controllers/Settings/LookController.php:38
* @route '/settings/look'
*/
destroy.delete = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(options),
    method: 'delete',
})

const LookController = { edit, update, destroy }

export default LookController