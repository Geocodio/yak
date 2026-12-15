import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::update
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:39
* @route '/automations/built-in/sentry/policy'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/automations/built-in/sentry/policy',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::update
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:39
* @route '/automations/built-in/sentry/policy'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\BuiltInAutomationController::update
* @see app/Http/Controllers/Automations/BuiltInAutomationController.php:39
* @route '/automations/built-in/sentry/policy'
*/
update.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

const sentryPolicy = {
    update: Object.assign(update, update),
}

export default sentryPolicy