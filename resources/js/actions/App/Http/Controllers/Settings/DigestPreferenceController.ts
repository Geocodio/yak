import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\DigestPreferenceController::update
* @see app/Http/Controllers/Settings/DigestPreferenceController.php:14
* @route '/settings/digest'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/settings/digest',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\DigestPreferenceController::update
* @see app/Http/Controllers/Settings/DigestPreferenceController.php:14
* @route '/settings/digest'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\DigestPreferenceController::update
* @see app/Http/Controllers/Settings/DigestPreferenceController.php:14
* @route '/settings/digest'
*/
update.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

const DigestPreferenceController = { update }

export default DigestPreferenceController