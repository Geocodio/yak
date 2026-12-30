import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewListController::index
* @see app/Http/Controllers/Reviews/ReviewListController.php:21
* @route '/reviews'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/reviews',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::index
* @see app/Http/Controllers/Reviews/ReviewListController.php:21
* @route '/reviews'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::index
* @see app/Http/Controllers/Reviews/ReviewListController.php:21
* @route '/reviews'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::index
* @see app/Http/Controllers/Reviews/ReviewListController.php:21
* @route '/reviews'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::retry
* @see app/Http/Controllers/Reviews/ReviewListController.php:37
* @route '/reviews/sync'
*/
export const retry = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(options),
    method: 'post',
})

retry.definition = {
    methods: ["post"],
    url: '/reviews/sync',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::retry
* @see app/Http/Controllers/Reviews/ReviewListController.php:37
* @route '/reviews/sync'
*/
retry.url = (options?: RouteQueryOptions) => {
    return retry.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::retry
* @see app/Http/Controllers/Reviews/ReviewListController.php:37
* @route '/reviews/sync'
*/
retry.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(options),
    method: 'post',
})

const ReviewListController = { index, retry }

export default ReviewListController