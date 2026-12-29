import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../wayfinder'
/**
* @see \App\Http\Controllers\ErrorFixController::close
* @see app/Http/Controllers/ErrorFixController.php:39
* @route '/error-fixes/close'
*/
export const close = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: close.url(options),
    method: 'post',
})

close.definition = {
    methods: ["post"],
    url: '/error-fixes/close',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ErrorFixController::close
* @see app/Http/Controllers/ErrorFixController.php:39
* @route '/error-fixes/close'
*/
close.url = (options?: RouteQueryOptions) => {
    return close.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\ErrorFixController::close
* @see app/Http/Controllers/ErrorFixController.php:39
* @route '/error-fixes/close'
*/
close.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: close.url(options),
    method: 'post',
})

const errorFixes = {
    close: Object.assign(close, close),
}

export default errorFixes