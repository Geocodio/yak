import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationListController::index
* @see app/Http/Controllers/Automations/AutomationListController.php:29
* @route '/automations'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/automations',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Automations\AutomationListController::index
* @see app/Http/Controllers/Automations/AutomationListController.php:29
* @route '/automations'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationListController::index
* @see app/Http/Controllers/Automations/AutomationListController.php:29
* @route '/automations'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Automations\AutomationListController::index
* @see app/Http/Controllers/Automations/AutomationListController.php:29
* @route '/automations'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

const AutomationListController = { index }

export default AutomationListController