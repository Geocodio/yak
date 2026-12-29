import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\ReviewAppController::record
* @see app/Http/Controllers/ReviewAppController.php:148
* @route '/reviews/{repoSlug}/{number}/video'
*/
export const record = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: record.url(args, options),
    method: 'post',
})

record.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/video',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewAppController::record
* @see app/Http/Controllers/ReviewAppController.php:148
* @route '/reviews/{repoSlug}/{number}/video'
*/
record.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return record.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::record
* @see app/Http/Controllers/ReviewAppController.php:148
* @route '/reviews/{repoSlug}/{number}/video'
*/
record.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: record.url(args, options),
    method: 'post',
})

const video = {
    record: Object.assign(record, record),
}

export default video