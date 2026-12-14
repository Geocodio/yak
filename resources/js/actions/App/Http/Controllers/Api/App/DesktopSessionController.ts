import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Api\App\DesktopSessionController::__invoke
* @see app/Http/Controllers/Api/App/DesktopSessionController.php:19
* @route '/api/app/v1/desktop-session'
*/
const DesktopSessionController = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: DesktopSessionController.url(options),
    method: 'post',
})

DesktopSessionController.definition = {
    methods: ["post"],
    url: '/api/app/v1/desktop-session',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Api\App\DesktopSessionController::__invoke
* @see app/Http/Controllers/Api/App/DesktopSessionController.php:19
* @route '/api/app/v1/desktop-session'
*/
DesktopSessionController.url = (options?: RouteQueryOptions) => {
    return DesktopSessionController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\App\DesktopSessionController::__invoke
* @see app/Http/Controllers/Api/App/DesktopSessionController.php:19
* @route '/api/app/v1/desktop-session'
*/
DesktopSessionController.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: DesktopSessionController.url(options),
    method: 'post',
})

export default DesktopSessionController