import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::index
* @see app/Http/Controllers/Settings/DatasetLoginController.php:17
* @route '/settings/dataset-logins'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/settings/dataset-logins',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::index
* @see app/Http/Controllers/Settings/DatasetLoginController.php:17
* @route '/settings/dataset-logins'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::index
* @see app/Http/Controllers/Settings/DatasetLoginController.php:17
* @route '/settings/dataset-logins'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::index
* @see app/Http/Controllers/Settings/DatasetLoginController.php:17
* @route '/settings/dataset-logins'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::store
* @see app/Http/Controllers/Settings/DatasetLoginController.php:30
* @route '/settings/dataset-logins'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/settings/dataset-logins',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::store
* @see app/Http/Controllers/Settings/DatasetLoginController.php:30
* @route '/settings/dataset-logins'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::store
* @see app/Http/Controllers/Settings/DatasetLoginController.php:30
* @route '/settings/dataset-logins'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::update
* @see app/Http/Controllers/Settings/DatasetLoginController.php:37
* @route '/settings/dataset-logins/{login}'
*/
export const update = (args: { login: string | number | { id: string | number } } | [login: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/settings/dataset-logins/{login}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::update
* @see app/Http/Controllers/Settings/DatasetLoginController.php:37
* @route '/settings/dataset-logins/{login}'
*/
update.url = (args: { login: string | number | { id: string | number } } | [login: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { login: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { login: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            login: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        login: typeof args.login === 'object'
        ? args.login.id
        : args.login,
    }

    return update.definition.url
            .replace('{login}', parsedArgs.login.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::update
* @see app/Http/Controllers/Settings/DatasetLoginController.php:37
* @route '/settings/dataset-logins/{login}'
*/
update.patch = (args: { login: string | number | { id: string | number } } | [login: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::destroy
* @see app/Http/Controllers/Settings/DatasetLoginController.php:44
* @route '/settings/dataset-logins/{login}'
*/
export const destroy = (args: { login: string | number | { id: string | number } } | [login: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/settings/dataset-logins/{login}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::destroy
* @see app/Http/Controllers/Settings/DatasetLoginController.php:44
* @route '/settings/dataset-logins/{login}'
*/
destroy.url = (args: { login: string | number | { id: string | number } } | [login: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { login: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { login: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            login: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        login: typeof args.login === 'object'
        ? args.login.id
        : args.login,
    }

    return destroy.definition.url
            .replace('{login}', parsedArgs.login.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\DatasetLoginController::destroy
* @see app/Http/Controllers/Settings/DatasetLoginController.php:44
* @route '/settings/dataset-logins/{login}'
*/
destroy.delete = (args: { login: string | number | { id: string | number } } | [login: string | number | { id: string | number } ] | string | number | { id: string | number }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

const DatasetLoginController = { index, store, update, destroy }

export default DatasetLoginController