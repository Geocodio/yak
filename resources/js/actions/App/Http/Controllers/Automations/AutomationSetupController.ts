import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationSetupController::store
* @see app/Http/Controllers/Automations/AutomationSetupController.php:16
* @route '/automations/setup'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/automations/setup',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationSetupController::store
* @see app/Http/Controllers/Automations/AutomationSetupController.php:16
* @route '/automations/setup'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationSetupController::store
* @see app/Http/Controllers/Automations/AutomationSetupController.php:16
* @route '/automations/setup'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

const AutomationSetupController = { store }

export default AutomationSetupController