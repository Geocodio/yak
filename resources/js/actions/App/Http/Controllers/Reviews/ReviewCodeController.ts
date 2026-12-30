import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::files
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:19
* @route '/reviews/{repoSlug}/{number}/files'
*/
export const files = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: files.url(args, options),
    method: 'get',
})

files.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/files',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::files
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:19
* @route '/reviews/{repoSlug}/{number}/files'
*/
files.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return files.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::files
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:19
* @route '/reviews/{repoSlug}/{number}/files'
*/
files.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: files.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::files
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:19
* @route '/reviews/{repoSlug}/{number}/files'
*/
files.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: files.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::tree
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:30
* @route '/reviews/{repoSlug}/{number}/tree'
*/
export const tree = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: tree.url(args, options),
    method: 'get',
})

tree.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/tree',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::tree
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:30
* @route '/reviews/{repoSlug}/{number}/tree'
*/
tree.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return tree.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::tree
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:30
* @route '/reviews/{repoSlug}/{number}/tree'
*/
tree.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: tree.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::tree
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:30
* @route '/reviews/{repoSlug}/{number}/tree'
*/
tree.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: tree.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::content
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:37
* @route '/reviews/{repoSlug}/{number}/content'
*/
export const content = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: content.url(args, options),
    method: 'get',
})

content.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/content',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::content
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:37
* @route '/reviews/{repoSlug}/{number}/content'
*/
content.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return content.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::content
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:37
* @route '/reviews/{repoSlug}/{number}/content'
*/
content.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: content.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewCodeController::content
* @see app/Http/Controllers/Reviews/ReviewCodeController.php:37
* @route '/reviews/{repoSlug}/{number}/content'
*/
content.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: content.url(args, options),
    method: 'head',
})

const ReviewCodeController = { files, tree, content }

export default ReviewCodeController