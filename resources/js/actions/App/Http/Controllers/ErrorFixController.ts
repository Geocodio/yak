import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\ErrorFixController::index
* @see app/Http/Controllers/ErrorFixController.php:24
* @route '/observations/open'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/observations/open',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ErrorFixController::index
* @see app/Http/Controllers/ErrorFixController.php:24
* @route '/observations/open'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\ErrorFixController::index
* @see app/Http/Controllers/ErrorFixController.php:24
* @route '/observations/open'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ErrorFixController::index
* @see app/Http/Controllers/ErrorFixController.php:24
* @route '/observations/open'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\ErrorFixController::close
* @see app/Http/Controllers/ErrorFixController.php:39
* @route '/observations/open/close'
*/
export const close = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: close.url(options),
    method: 'post',
})

close.definition = {
    methods: ["post"],
    url: '/observations/open/close',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ErrorFixController::close
* @see app/Http/Controllers/ErrorFixController.php:39
* @route '/observations/open/close'
*/
close.url = (options?: RouteQueryOptions) => {
    return close.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\ErrorFixController::close
* @see app/Http/Controllers/ErrorFixController.php:39
* @route '/observations/open/close'
*/
close.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: close.url(options),
    method: 'post',
})

const ErrorFixController = { index, close }

export default ErrorFixController