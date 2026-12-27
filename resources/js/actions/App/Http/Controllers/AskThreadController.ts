import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\AskThreadController::__invoke
* @see app/Http/Controllers/AskThreadController.php:29
* @route '/ask/threads'
*/
const AskThreadController = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: AskThreadController.url(options),
    method: 'post',
})

AskThreadController.definition = {
    methods: ["post"],
    url: '/ask/threads',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AskThreadController::__invoke
* @see app/Http/Controllers/AskThreadController.php:29
* @route '/ask/threads'
*/
AskThreadController.url = (options?: RouteQueryOptions) => {
    return AskThreadController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AskThreadController::__invoke
* @see app/Http/Controllers/AskThreadController.php:29
* @route '/ask/threads'
*/
AskThreadController.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: AskThreadController.url(options),
    method: 'post',
})

export default AskThreadController