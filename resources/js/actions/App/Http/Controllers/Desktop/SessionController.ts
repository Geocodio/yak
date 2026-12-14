import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Desktop\SessionController::__invoke
* @see app/Http/Controllers/Desktop/SessionController.php:29
* @route '/desktop/session'
*/
const SessionController = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: SessionController.url(options),
    method: 'post',
})

SessionController.definition = {
    methods: ["post"],
    url: '/desktop/session',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Desktop\SessionController::__invoke
* @see app/Http/Controllers/Desktop/SessionController.php:29
* @route '/desktop/session'
*/
SessionController.url = (options?: RouteQueryOptions) => {
    return SessionController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Desktop\SessionController::__invoke
* @see app/Http/Controllers/Desktop/SessionController.php:29
* @route '/desktop/session'
*/
SessionController.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: SessionController.url(options),
    method: 'post',
})

export default SessionController