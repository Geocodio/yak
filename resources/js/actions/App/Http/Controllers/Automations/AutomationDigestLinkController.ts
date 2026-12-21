import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationDigestLinkController::__invoke
* @see app/Http/Controllers/Automations/AutomationDigestLinkController.php:21
* @route '/automations-digest/open'
*/
const AutomationDigestLinkController = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: AutomationDigestLinkController.url(options),
    method: 'get',
})

AutomationDigestLinkController.definition = {
    methods: ["get","head"],
    url: '/automations-digest/open',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Automations\AutomationDigestLinkController::__invoke
* @see app/Http/Controllers/Automations/AutomationDigestLinkController.php:21
* @route '/automations-digest/open'
*/
AutomationDigestLinkController.url = (options?: RouteQueryOptions) => {
    return AutomationDigestLinkController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationDigestLinkController::__invoke
* @see app/Http/Controllers/Automations/AutomationDigestLinkController.php:21
* @route '/automations-digest/open'
*/
AutomationDigestLinkController.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: AutomationDigestLinkController.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Automations\AutomationDigestLinkController::__invoke
* @see app/Http/Controllers/Automations/AutomationDigestLinkController.php:21
* @route '/automations-digest/open'
*/
AutomationDigestLinkController.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: AutomationDigestLinkController.url(options),
    method: 'head',
})

export default AutomationDigestLinkController