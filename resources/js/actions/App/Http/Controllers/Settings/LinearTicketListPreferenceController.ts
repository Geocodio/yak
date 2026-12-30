import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\LinearTicketListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/LinearTicketListPreferenceController.php:16
* @route '/settings/linear-ticket-list'
*/
const LinearTicketListPreferenceController = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: LinearTicketListPreferenceController.url(options),
    method: 'patch',
})

LinearTicketListPreferenceController.definition = {
    methods: ["patch"],
    url: '/settings/linear-ticket-list',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\LinearTicketListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/LinearTicketListPreferenceController.php:16
* @route '/settings/linear-ticket-list'
*/
LinearTicketListPreferenceController.url = (options?: RouteQueryOptions) => {
    return LinearTicketListPreferenceController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\LinearTicketListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/LinearTicketListPreferenceController.php:16
* @route '/settings/linear-ticket-list'
*/
LinearTicketListPreferenceController.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: LinearTicketListPreferenceController.url(options),
    method: 'patch',
})

export default LinearTicketListPreferenceController