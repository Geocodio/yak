import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\UsageLimitsController::__invoke
* @see app/Http/Controllers/UsageLimitsController.php:14
* @route '/usage-limits'
*/
const UsageLimitsController = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: UsageLimitsController.url(options),
    method: 'get',
})

UsageLimitsController.definition = {
    methods: ["get","head"],
    url: '/usage-limits',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\UsageLimitsController::__invoke
* @see app/Http/Controllers/UsageLimitsController.php:14
* @route '/usage-limits'
*/
UsageLimitsController.url = (options?: RouteQueryOptions) => {
    return UsageLimitsController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\UsageLimitsController::__invoke
* @see app/Http/Controllers/UsageLimitsController.php:14
* @route '/usage-limits'
*/
UsageLimitsController.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: UsageLimitsController.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\UsageLimitsController::__invoke
* @see app/Http/Controllers/UsageLimitsController.php:14
* @route '/usage-limits'
*/
UsageLimitsController.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: UsageLimitsController.url(options),
    method: 'head',
})

export default UsageLimitsController