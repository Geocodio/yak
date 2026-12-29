import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewIssueSearchController::__invoke
* @see app/Http/Controllers/Reviews/ReviewIssueSearchController.php:18
* @route '/reviews/{repoSlug}/{number}/linear-issues'
*/
const ReviewIssueSearchController = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: ReviewIssueSearchController.url(args, options),
    method: 'get',
})

ReviewIssueSearchController.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/linear-issues',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewIssueSearchController::__invoke
* @see app/Http/Controllers/Reviews/ReviewIssueSearchController.php:18
* @route '/reviews/{repoSlug}/{number}/linear-issues'
*/
ReviewIssueSearchController.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return ReviewIssueSearchController.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewIssueSearchController::__invoke
* @see app/Http/Controllers/Reviews/ReviewIssueSearchController.php:18
* @route '/reviews/{repoSlug}/{number}/linear-issues'
*/
ReviewIssueSearchController.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: ReviewIssueSearchController.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewIssueSearchController::__invoke
* @see app/Http/Controllers/Reviews/ReviewIssueSearchController.php:18
* @route '/reviews/{repoSlug}/{number}/linear-issues'
*/
ReviewIssueSearchController.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: ReviewIssueSearchController.url(args, options),
    method: 'head',
})

export default ReviewIssueSearchController