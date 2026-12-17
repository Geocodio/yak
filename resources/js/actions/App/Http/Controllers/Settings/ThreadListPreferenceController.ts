import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\ThreadListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/ThreadListPreferenceController.php:15
* @route '/settings/thread-list'
*/
const ThreadListPreferenceController = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: ThreadListPreferenceController.url(options),
    method: 'patch',
})

ThreadListPreferenceController.definition = {
    methods: ["patch"],
    url: '/settings/thread-list',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\ThreadListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/ThreadListPreferenceController.php:15
* @route '/settings/thread-list'
*/
ThreadListPreferenceController.url = (options?: RouteQueryOptions) => {
    return ThreadListPreferenceController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ThreadListPreferenceController::__invoke
* @see app/Http/Controllers/Settings/ThreadListPreferenceController.php:15
* @route '/settings/thread-list'
*/
ThreadListPreferenceController.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: ThreadListPreferenceController.url(options),
    method: 'patch',
})

export default ThreadListPreferenceController