import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\NewThreadFormController::__invoke
* @see app/Http/Controllers/Threads/NewThreadFormController.php:13
* @route '/threads/new/form'
*/
const NewThreadFormController = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: NewThreadFormController.url(options),
    method: 'get',
})

NewThreadFormController.definition = {
    methods: ["get","head"],
    url: '/threads/new/form',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\NewThreadFormController::__invoke
* @see app/Http/Controllers/Threads/NewThreadFormController.php:13
* @route '/threads/new/form'
*/
NewThreadFormController.url = (options?: RouteQueryOptions) => {
    return NewThreadFormController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\NewThreadFormController::__invoke
* @see app/Http/Controllers/Threads/NewThreadFormController.php:13
* @route '/threads/new/form'
*/
NewThreadFormController.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: NewThreadFormController.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\NewThreadFormController::__invoke
* @see app/Http/Controllers/Threads/NewThreadFormController.php:13
* @route '/threads/new/form'
*/
NewThreadFormController.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: NewThreadFormController.url(options),
    method: 'head',
})

export default NewThreadFormController