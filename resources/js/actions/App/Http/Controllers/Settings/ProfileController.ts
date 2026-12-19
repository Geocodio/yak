import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\ProfileController::edit
* @see app/Http/Controllers/Settings/ProfileController.php:24
* @route '/settings/profile'
*/
export const edit = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: edit.url(options),
    method: 'get',
})

edit.definition = {
    methods: ["get","head"],
    url: '/settings/profile',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\ProfileController::edit
* @see app/Http/Controllers/Settings/ProfileController.php:24
* @route '/settings/profile'
*/
edit.url = (options?: RouteQueryOptions) => {
    return edit.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ProfileController::edit
* @see app/Http/Controllers/Settings/ProfileController.php:24
* @route '/settings/profile'
*/
edit.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: edit.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\ProfileController::edit
* @see app/Http/Controllers/Settings/ProfileController.php:24
* @route '/settings/profile'
*/
edit.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: edit.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\ProfileController::update
* @see app/Http/Controllers/Settings/ProfileController.php:45
* @route '/settings/profile'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/settings/profile',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\ProfileController::update
* @see app/Http/Controllers/Settings/ProfileController.php:45
* @route '/settings/profile'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ProfileController::update
* @see app/Http/Controllers/Settings/ProfileController.php:45
* @route '/settings/profile'
*/
update.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Settings\ProfileController::updateDirectMessages
* @see app/Http/Controllers/Settings/ProfileController.php:65
* @route '/settings/profile/direct-messages'
*/
export const updateDirectMessages = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: updateDirectMessages.url(options),
    method: 'patch',
})

updateDirectMessages.definition = {
    methods: ["patch"],
    url: '/settings/profile/direct-messages',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\ProfileController::updateDirectMessages
* @see app/Http/Controllers/Settings/ProfileController.php:65
* @route '/settings/profile/direct-messages'
*/
updateDirectMessages.url = (options?: RouteQueryOptions) => {
    return updateDirectMessages.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ProfileController::updateDirectMessages
* @see app/Http/Controllers/Settings/ProfileController.php:65
* @route '/settings/profile/direct-messages'
*/
updateDirectMessages.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: updateDirectMessages.url(options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Settings\ProfileController::updateDefaultThreadVisibility
* @see app/Http/Controllers/Settings/ProfileController.php:74
* @route '/settings/profile/default-thread-visibility'
*/
export const updateDefaultThreadVisibility = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: updateDefaultThreadVisibility.url(options),
    method: 'patch',
})

updateDefaultThreadVisibility.definition = {
    methods: ["patch"],
    url: '/settings/profile/default-thread-visibility',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\ProfileController::updateDefaultThreadVisibility
* @see app/Http/Controllers/Settings/ProfileController.php:74
* @route '/settings/profile/default-thread-visibility'
*/
updateDefaultThreadVisibility.url = (options?: RouteQueryOptions) => {
    return updateDefaultThreadVisibility.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ProfileController::updateDefaultThreadVisibility
* @see app/Http/Controllers/Settings/ProfileController.php:74
* @route '/settings/profile/default-thread-visibility'
*/
updateDefaultThreadVisibility.patch = (options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: updateDefaultThreadVisibility.url(options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Settings\ProfileController::resendVerification
* @see app/Http/Controllers/Settings/ProfileController.php:83
* @route '/settings/profile/resend-verification'
*/
export const resendVerification = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: resendVerification.url(options),
    method: 'post',
})

resendVerification.definition = {
    methods: ["post"],
    url: '/settings/profile/resend-verification',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Settings\ProfileController::resendVerification
* @see app/Http/Controllers/Settings/ProfileController.php:83
* @route '/settings/profile/resend-verification'
*/
resendVerification.url = (options?: RouteQueryOptions) => {
    return resendVerification.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ProfileController::resendVerification
* @see app/Http/Controllers/Settings/ProfileController.php:83
* @route '/settings/profile/resend-verification'
*/
resendVerification.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: resendVerification.url(options),
    method: 'post',
})

const ProfileController = { edit, update, updateDirectMessages, updateDefaultThreadVisibility, resendVerification }

export default ProfileController