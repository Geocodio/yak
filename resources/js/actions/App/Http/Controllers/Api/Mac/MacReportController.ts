import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Api\Mac\MacReportController::__invoke
* @see app/Http/Controllers/Api/Mac/MacReportController.php:15
* @route '/api/mac/v1/report'
*/
const MacReportController = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: MacReportController.url(options),
    method: 'post',
})

MacReportController.definition = {
    methods: ["post"],
    url: '/api/mac/v1/report',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Api\Mac\MacReportController::__invoke
* @see app/Http/Controllers/Api/Mac/MacReportController.php:15
* @route '/api/mac/v1/report'
*/
MacReportController.url = (options?: RouteQueryOptions) => {
    return MacReportController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\Mac\MacReportController::__invoke
* @see app/Http/Controllers/Api/Mac/MacReportController.php:15
* @route '/api/mac/v1/report'
*/
MacReportController.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: MacReportController.url(options),
    method: 'post',
})

export default MacReportController