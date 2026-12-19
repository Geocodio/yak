import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\YakUpdateController::__invoke
* @see app/Http/Controllers/YakUpdateController.php:13
* @route '/yak-update'
*/
const YakUpdateController = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: YakUpdateController.url(options),
    method: 'get',
})

YakUpdateController.definition = {
    methods: ["get","head"],
    url: '/yak-update',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\YakUpdateController::__invoke
* @see app/Http/Controllers/YakUpdateController.php:13
* @route '/yak-update'
*/
YakUpdateController.url = (options?: RouteQueryOptions) => {
    return YakUpdateController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\YakUpdateController::__invoke
* @see app/Http/Controllers/YakUpdateController.php:13
* @route '/yak-update'
*/
YakUpdateController.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: YakUpdateController.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\YakUpdateController::__invoke
* @see app/Http/Controllers/YakUpdateController.php:13
* @route '/yak-update'
*/
YakUpdateController.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: YakUpdateController.url(options),
    method: 'head',
})

export default YakUpdateController