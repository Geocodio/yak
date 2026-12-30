import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\AskPictureController::__invoke
* @see app/Http/Controllers/AskPictureController.php:13
* @route '/ask/pictures/{picture}'
*/
const AskPictureController = (args: { picture: string | number } | [picture: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: AskPictureController.url(args, options),
    method: 'get',
})

AskPictureController.definition = {
    methods: ["get","head"],
    url: '/ask/pictures/{picture}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\AskPictureController::__invoke
* @see app/Http/Controllers/AskPictureController.php:13
* @route '/ask/pictures/{picture}'
*/
AskPictureController.url = (args: { picture: string | number } | [picture: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { picture: args }
    }

    if (Array.isArray(args)) {
        args = {
            picture: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        picture: args.picture,
    }

    return AskPictureController.definition.url
            .replace('{picture}', parsedArgs.picture.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\AskPictureController::__invoke
* @see app/Http/Controllers/AskPictureController.php:13
* @route '/ask/pictures/{picture}'
*/
AskPictureController.get = (args: { picture: string | number } | [picture: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: AskPictureController.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\AskPictureController::__invoke
* @see app/Http/Controllers/AskPictureController.php:13
* @route '/ask/pictures/{picture}'
*/
AskPictureController.head = (args: { picture: string | number } | [picture: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: AskPictureController.url(args, options),
    method: 'head',
})

export default AskPictureController