import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../wayfinder'
import runs from './runs'
/**
* @see \App\Http\Controllers\Api\Mac\MacReportController::__invoke
* @see app/Http/Controllers/Api/Mac/MacReportController.php:15
* @route '/api/mac/v1/report'
*/
export const report = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: report.url(options),
    method: 'post',
})

report.definition = {
    methods: ["post"],
    url: '/api/mac/v1/report',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Api\Mac\MacReportController::__invoke
* @see app/Http/Controllers/Api/Mac/MacReportController.php:15
* @route '/api/mac/v1/report'
*/
report.url = (options?: RouteQueryOptions) => {
    return report.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\Mac\MacReportController::__invoke
* @see app/Http/Controllers/Api/Mac/MacReportController.php:15
* @route '/api/mac/v1/report'
*/
report.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: report.url(options),
    method: 'post',
})

const mac = {
    report: Object.assign(report, report),
    runs: Object.assign(runs, runs),
}

export default mac