import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\AskThreadController::__invoke
* @see app/Http/Controllers/AskThreadController.php:24
* @route '/ask/threads'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/ask/threads',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AskThreadController::__invoke
* @see app/Http/Controllers/AskThreadController.php:24
* @route '/ask/threads'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AskThreadController::__invoke
* @see app/Http/Controllers/AskThreadController.php:24
* @route '/ask/threads'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

const threads = {
    store: Object.assign(store, store),
}

export default threads