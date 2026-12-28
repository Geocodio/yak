import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\LinearTicketListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/LinearTicketListPreferenceController.php:16
* @route '/settings/linear-ticket-list'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/settings/linear-ticket-list',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\LinearTicketListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/LinearTicketListPreferenceController.php:16
* @route '/settings/linear-ticket-list'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\LinearTicketListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/LinearTicketListPreferenceController.php:16
* @route '/settings/linear-ticket-list'
*/
update.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

const linearTicketList = {
    update: Object.assign(update, update),
}

export default linearTicketList