import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\NewThreadFormController::__invoke
* @see app/Http/Controllers/Threads/NewThreadFormController.php:14
* @route '/threads/new/form'
*/
export const form = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: form.url(options),
    method: 'get',
})

form.definition = {
    methods: ["get","head"],
    url: '/threads/new/form',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\NewThreadFormController::__invoke
* @see app/Http/Controllers/Threads/NewThreadFormController.php:14
* @route '/threads/new/form'
*/
form.url = (options?: RouteQueryOptions) => {
    return form.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\NewThreadFormController::__invoke
* @see app/Http/Controllers/Threads/NewThreadFormController.php:14
* @route '/threads/new/form'
*/
form.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: form.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\NewThreadFormController::__invoke
* @see app/Http/Controllers/Threads/NewThreadFormController.php:14
* @route '/threads/new/form'
*/
form.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: form.url(options),
    method: 'head',
})

const newMethod = {
    form: Object.assign(form, form),
}

export default newMethod