import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../wayfinder'
/**
* @see \App\Http\Controllers\ErrorFixController::open
* @see app/Http/Controllers/ErrorFixController.php:24
* @route '/observations/open'
*/
export const open = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: open.url(options),
    method: 'get',
})

open.definition = {
    methods: ["get","head"],
    url: '/observations/open',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ErrorFixController::open
* @see app/Http/Controllers/ErrorFixController.php:24
* @route '/observations/open'
*/
open.url = (options?: RouteQueryOptions) => {
    return open.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\ErrorFixController::open
* @see app/Http/Controllers/ErrorFixController.php:24
* @route '/observations/open'
*/
open.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: open.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ErrorFixController::open
* @see app/Http/Controllers/ErrorFixController.php:24
* @route '/observations/open'
*/
open.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: open.url(options),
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

const observations = {
    open: Object.assign(open, open),
    close: Object.assign(close, close),
}

export default observations