import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\ThreadListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/ThreadListPreferenceController.php:16
* @route '/settings/thread-list'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/settings/thread-list',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\ThreadListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/ThreadListPreferenceController.php:16
* @route '/settings/thread-list'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ThreadListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/ThreadListPreferenceController.php:16
* @route '/settings/thread-list'
*/
update.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

const threadList = {
    update: Object.assign(update, update),
}

export default threadList