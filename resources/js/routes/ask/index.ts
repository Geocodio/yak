import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../wayfinder'
import pictures from './pictures'
import threads from './threads'
/**
* @see \App\Http\Controllers\AskController::index
* @see app/Http/Controllers/AskController.php:24
* @route '/ask/messages'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/ask/messages',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\AskController::index
* @see app/Http/Controllers/AskController.php:24
* @route '/ask/messages'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AskController::index
* @see app/Http/Controllers/AskController.php:24
* @route '/ask/messages'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\AskController::index
* @see app/Http/Controllers/AskController.php:24
* @route '/ask/messages'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\AskController::store
* @see app/Http/Controllers/AskController.php:33
* @route '/ask/messages'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/ask/messages',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AskController::store
* @see app/Http/Controllers/AskController.php:33
* @route '/ask/messages'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AskController::store
* @see app/Http/Controllers/AskController.php:33
* @route '/ask/messages'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AskController::seen
* @see app/Http/Controllers/AskController.php:40
* @route '/ask/seen'
*/
export const seen = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: seen.url(options),
    method: 'post',
})

seen.definition = {
    methods: ["post"],
    url: '/ask/seen',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AskController::seen
* @see app/Http/Controllers/AskController.php:40
* @route '/ask/seen'
*/
seen.url = (options?: RouteQueryOptions) => {
    return seen.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AskController::seen
* @see app/Http/Controllers/AskController.php:40
* @route '/ask/seen'
*/
seen.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: seen.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\AskController::stop
* @see app/Http/Controllers/AskController.php:47
* @route '/ask/messages/{message}/stop'
*/
export const stop = (args: { message: string | number } | [message: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: stop.url(args, options),
    method: 'post',
})

stop.definition = {
    methods: ["post"],
    url: '/ask/messages/{message}/stop',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\AskController::stop
* @see app/Http/Controllers/AskController.php:47
* @route '/ask/messages/{message}/stop'
*/
stop.url = (args: { message: string | number } | [message: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { message: args }
    }

    if (Array.isArray(args)) {
        args = {
            message: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        message: args.message,
    }

    return stop.definition.url
            .replace('{message}', parsedArgs.message.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\AskController::stop
* @see app/Http/Controllers/AskController.php:47
* @route '/ask/messages/{message}/stop'
*/
stop.post = (args: { message: string | number } | [message: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: stop.url(args, options),
    method: 'post',
})

const ask = {
    index: Object.assign(index, index),
    store: Object.assign(store, store),
    pictures: Object.assign(pictures, pictures),
    seen: Object.assign(seen, seen),
    threads: Object.assign(threads, threads),
    stop: Object.assign(stop, stop),
}

export default ask