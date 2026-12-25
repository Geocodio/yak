import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Ideas\IdeaController::__invoke
* @see app/Http/Controllers/Ideas/IdeaController.php:23
* @route '/ideas'
*/
const IdeaController = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: IdeaController.url(options),
    method: 'get',
})

IdeaController.definition = {
    methods: ["get","head"],
    url: '/ideas',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Ideas\IdeaController::__invoke
* @see app/Http/Controllers/Ideas/IdeaController.php:23
* @route '/ideas'
*/
IdeaController.url = (options?: RouteQueryOptions) => {
    return IdeaController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Ideas\IdeaController::__invoke
* @see app/Http/Controllers/Ideas/IdeaController.php:23
* @route '/ideas'
*/
IdeaController.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: IdeaController.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Ideas\IdeaController::__invoke
* @see app/Http/Controllers/Ideas/IdeaController.php:23
* @route '/ideas'
*/
IdeaController.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: IdeaController.url(options),
    method: 'head',
})

export default IdeaController