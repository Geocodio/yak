import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Projects\ProjectRoadmapController::__invoke
* @see app/Http/Controllers/Projects/ProjectRoadmapController.php:39
* @route '/projects/{project}/roadmap'
*/
const ProjectRoadmapController = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ProjectRoadmapController.url(args, options),
    method: 'post',
})

ProjectRoadmapController.definition = {
    methods: ["post"],
    url: '/projects/{project}/roadmap',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Projects\ProjectRoadmapController::__invoke
* @see app/Http/Controllers/Projects/ProjectRoadmapController.php:39
* @route '/projects/{project}/roadmap'
*/
ProjectRoadmapController.url = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { project: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { project: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            project: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        project: typeof args.project === 'object'
        ? args.project.public_id
        : args.project,
    }

    return ProjectRoadmapController.definition.url
            .replace('{project}', parsedArgs.project.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Projects\ProjectRoadmapController::__invoke
* @see app/Http/Controllers/Projects/ProjectRoadmapController.php:39
* @route '/projects/{project}/roadmap'
*/
ProjectRoadmapController.post = (args: { project: string | number | { public_id: string | number } } | [project: string | number | { public_id: string | number } ] | string | number | { public_id: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ProjectRoadmapController.url(args, options),
    method: 'post',
})

export default ProjectRoadmapController