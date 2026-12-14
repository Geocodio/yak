import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../wayfinder'
/**
* @see \App\Http\Controllers\Desktop\SessionController::__invoke
* @see app/Http/Controllers/Desktop/SessionController.php:28
* @route '/desktop/session'
*/
export const session = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: session.url(options),
    method: 'post',
})

session.definition = {
    methods: ["post"],
    url: '/desktop/session',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Desktop\SessionController::__invoke
* @see app/Http/Controllers/Desktop/SessionController.php:28
* @route '/desktop/session'
*/
session.url = (options?: RouteQueryOptions) => {
    return session.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Desktop\SessionController::__invoke
* @see app/Http/Controllers/Desktop/SessionController.php:28
* @route '/desktop/session'
*/
session.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: session.url(options),
    method: 'post',
})

const desktop = {
    session: Object.assign(session, session),
}

export default desktop