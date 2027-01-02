import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\OnePasswordController::index
* @see app/Http/Controllers/Settings/OnePasswordController.php:21
* @route '/settings/1password'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/settings/1password',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::index
* @see app/Http/Controllers/Settings/OnePasswordController.php:21
* @route '/settings/1password'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::index
* @see app/Http/Controllers/Settings/OnePasswordController.php:21
* @route '/settings/1password'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::index
* @see app/Http/Controllers/Settings/OnePasswordController.php:21
* @route '/settings/1password'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::store
* @see app/Http/Controllers/Settings/OnePasswordController.php:36
* @route '/settings/1password'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/settings/1password',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::store
* @see app/Http/Controllers/Settings/OnePasswordController.php:36
* @route '/settings/1password'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::store
* @see app/Http/Controllers/Settings/OnePasswordController.php:36
* @route '/settings/1password'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::check
* @see app/Http/Controllers/Settings/OnePasswordController.php:48
* @route '/settings/1password/check'
*/
export const check = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: check.url(options),
    method: 'post',
})

check.definition = {
    methods: ["post"],
    url: '/settings/1password/check',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::check
* @see app/Http/Controllers/Settings/OnePasswordController.php:48
* @route '/settings/1password/check'
*/
check.url = (options?: RouteQueryOptions) => {
    return check.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::check
* @see app/Http/Controllers/Settings/OnePasswordController.php:48
* @route '/settings/1password/check'
*/
check.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: check.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::destroy
* @see app/Http/Controllers/Settings/OnePasswordController.php:56
* @route '/settings/1password'
*/
export const destroy = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/settings/1password',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::destroy
* @see app/Http/Controllers/Settings/OnePasswordController.php:56
* @route '/settings/1password'
*/
destroy.url = (options?: RouteQueryOptions) => {
    return destroy.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\OnePasswordController::destroy
* @see app/Http/Controllers/Settings/OnePasswordController.php:56
* @route '/settings/1password'
*/
destroy.delete = (options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(options),
    method: 'delete',
})

const OnePasswordController = { index, store, check, destroy }

export default OnePasswordController