import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Repositories\BulkRepositoryController::store
* @see app/Http/Controllers/Repositories/BulkRepositoryController.php:29
* @route '/repos/bulk'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/repos/bulk',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\BulkRepositoryController::store
* @see app/Http/Controllers/Repositories/BulkRepositoryController.php:29
* @route '/repos/bulk'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\BulkRepositoryController::store
* @see app/Http/Controllers/Repositories/BulkRepositoryController.php:29
* @route '/repos/bulk'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Repositories\BulkRepositoryController::adding
* @see app/Http/Controllers/Repositories/BulkRepositoryController.php:62
* @route '/repos/adding'
*/
export const adding = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: adding.url(options),
    method: 'get',
})

adding.definition = {
    methods: ["get","head"],
    url: '/repos/adding',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Repositories\BulkRepositoryController::adding
* @see app/Http/Controllers/Repositories/BulkRepositoryController.php:62
* @route '/repos/adding'
*/
adding.url = (options?: RouteQueryOptions) => {
    return adding.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\BulkRepositoryController::adding
* @see app/Http/Controllers/Repositories/BulkRepositoryController.php:62
* @route '/repos/adding'
*/
adding.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: adding.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Repositories\BulkRepositoryController::adding
* @see app/Http/Controllers/Repositories/BulkRepositoryController.php:62
* @route '/repos/adding'
*/
adding.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: adding.url(options),
    method: 'head',
})

const BulkRepositoryController = { store, adding }

export default BulkRepositoryController