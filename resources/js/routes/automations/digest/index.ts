import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationDigestLinkController::__invoke
* @see app/Http/Controllers/Automations/AutomationDigestLinkController.php:21
* @route '/automations-digest/open'
*/
export const open = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: open.url(options),
    method: 'get',
})

open.definition = {
    methods: ["get","head"],
    url: '/automations-digest/open',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Automations\AutomationDigestLinkController::__invoke
* @see app/Http/Controllers/Automations/AutomationDigestLinkController.php:21
* @route '/automations-digest/open'
*/
open.url = (options?: RouteQueryOptions) => {
    return open.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationDigestLinkController::__invoke
* @see app/Http/Controllers/Automations/AutomationDigestLinkController.php:21
* @route '/automations-digest/open'
*/
open.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: open.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Automations\AutomationDigestLinkController::__invoke
* @see app/Http/Controllers/Automations/AutomationDigestLinkController.php:21
* @route '/automations-digest/open'
*/
open.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: open.url(options),
    method: 'head',
})

const digest = {
    open: Object.assign(open, open),
}

export default digest