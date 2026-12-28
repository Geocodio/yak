import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\RetryTemplateCopyController::__invoke
* @see app/Http/Controllers/RetryTemplateCopyController.php:21
* @route '/system/servers/{server}/copies/{copy}/retry'
*/
const RetryTemplateCopyController = (args: { server: string | number, copy: string | number | { id: string | number } } | [server: string | number, copy: string | number | { id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: RetryTemplateCopyController.url(args, options),
    method: 'post',
})

RetryTemplateCopyController.definition = {
    methods: ["post"],
    url: '/system/servers/{server}/copies/{copy}/retry',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\RetryTemplateCopyController::__invoke
* @see app/Http/Controllers/RetryTemplateCopyController.php:21
* @route '/system/servers/{server}/copies/{copy}/retry'
*/
RetryTemplateCopyController.url = (args: { server: string | number, copy: string | number | { id: string | number } } | [server: string | number, copy: string | number | { id: string | number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            server: args[0],
            copy: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        server: args.server,
        copy: typeof args.copy === 'object'
        ? args.copy.id
        : args.copy,
    }

    return RetryTemplateCopyController.definition.url
            .replace('{server}', parsedArgs.server.toString())
            .replace('{copy}', parsedArgs.copy.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\RetryTemplateCopyController::__invoke
* @see app/Http/Controllers/RetryTemplateCopyController.php:21
* @route '/system/servers/{server}/copies/{copy}/retry'
*/
RetryTemplateCopyController.post = (args: { server: string | number, copy: string | number | { id: string | number } } | [server: string | number, copy: string | number | { id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: RetryTemplateCopyController.url(args, options),
    method: 'post',
})

export default RetryTemplateCopyController