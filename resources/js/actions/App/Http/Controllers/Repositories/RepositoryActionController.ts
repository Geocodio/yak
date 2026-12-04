import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::showConcerns
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:27
* @route '/repos/{repository}/risk-profile'
*/
export const showConcerns = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: showConcerns.url(args, options),
    method: 'get',
})

showConcerns.definition = {
    methods: ["get","head"],
    url: '/repos/{repository}/risk-profile',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::showConcerns
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:27
* @route '/repos/{repository}/risk-profile'
*/
showConcerns.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { repository: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'slug' in args) {
        args = { repository: args.slug }
    }

    if (Array.isArray(args)) {
        args = {
            repository: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repository: typeof args.repository === 'object'
        ? args.repository.slug
        : args.repository,
    }

    return showConcerns.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::showConcerns
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:27
* @route '/repos/{repository}/risk-profile'
*/
showConcerns.get = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: showConcerns.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::showConcerns
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:27
* @route '/repos/{repository}/risk-profile'
*/
showConcerns.head = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: showConcerns.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::toggleActive
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:32
* @route '/repos/{repository}/toggle-active'
*/
export const toggleActive = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: toggleActive.url(args, options),
    method: 'post',
})

toggleActive.definition = {
    methods: ["post"],
    url: '/repos/{repository}/toggle-active',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::toggleActive
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:32
* @route '/repos/{repository}/toggle-active'
*/
toggleActive.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { repository: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'slug' in args) {
        args = { repository: args.slug }
    }

    if (Array.isArray(args)) {
        args = {
            repository: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repository: typeof args.repository === 'object'
        ? args.repository.slug
        : args.repository,
    }

    return toggleActive.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::toggleActive
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:32
* @route '/repos/{repository}/toggle-active'
*/
toggleActive.post = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: toggleActive.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::rerunSetup
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:40
* @route '/repos/{repository}/rerun-setup'
*/
export const rerunSetup = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rerunSetup.url(args, options),
    method: 'post',
})

rerunSetup.definition = {
    methods: ["post"],
    url: '/repos/{repository}/rerun-setup',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::rerunSetup
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:40
* @route '/repos/{repository}/rerun-setup'
*/
rerunSetup.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { repository: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'slug' in args) {
        args = { repository: args.slug }
    }

    if (Array.isArray(args)) {
        args = {
            repository: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repository: typeof args.repository === 'object'
        ? args.repository.slug
        : args.repository,
    }

    return rerunSetup.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::rerunSetup
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:40
* @route '/repos/{repository}/rerun-setup'
*/
rerunSetup.post = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rerunSetup.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::refreshConfig
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:49
* @route '/repos/{repository}/config/refresh'
*/
export const refreshConfig = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: refreshConfig.url(args, options),
    method: 'post',
})

refreshConfig.definition = {
    methods: ["post"],
    url: '/repos/{repository}/config/refresh',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::refreshConfig
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:49
* @route '/repos/{repository}/config/refresh'
*/
refreshConfig.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { repository: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'slug' in args) {
        args = { repository: args.slug }
    }

    if (Array.isArray(args)) {
        args = {
            repository: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repository: typeof args.repository === 'object'
        ? args.repository.slug
        : args.repository,
    }

    return refreshConfig.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::refreshConfig
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:49
* @route '/repos/{repository}/config/refresh'
*/
refreshConfig.post = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: refreshConfig.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::migrateConfig
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:56
* @route '/repos/{repository}/config/migrate'
*/
export const migrateConfig = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: migrateConfig.url(args, options),
    method: 'post',
})

migrateConfig.definition = {
    methods: ["post"],
    url: '/repos/{repository}/config/migrate',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::migrateConfig
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:56
* @route '/repos/{repository}/config/migrate'
*/
migrateConfig.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { repository: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'slug' in args) {
        args = { repository: args.slug }
    }

    if (Array.isArray(args)) {
        args = {
            repository: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repository: typeof args.repository === 'object'
        ? args.repository.slug
        : args.repository,
    }

    return migrateConfig.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::migrateConfig
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:56
* @route '/repos/{repository}/config/migrate'
*/
migrateConfig.post = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: migrateConfig.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::reviewOpenPrs
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:67
* @route '/repos/{repository}/review-open-prs'
*/
export const reviewOpenPrs = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reviewOpenPrs.url(args, options),
    method: 'post',
})

reviewOpenPrs.definition = {
    methods: ["post"],
    url: '/repos/{repository}/review-open-prs',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::reviewOpenPrs
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:67
* @route '/repos/{repository}/review-open-prs'
*/
reviewOpenPrs.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { repository: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'slug' in args) {
        args = { repository: args.slug }
    }

    if (Array.isArray(args)) {
        args = {
            repository: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repository: typeof args.repository === 'object'
        ? args.repository.slug
        : args.repository,
    }

    return reviewOpenPrs.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::reviewOpenPrs
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:67
* @route '/repos/{repository}/review-open-prs'
*/
reviewOpenPrs.post = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reviewOpenPrs.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::draftConcerns
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:18
* @route '/repos/{repository}/concerns/draft'
*/
export const draftConcerns = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: draftConcerns.url(args, options),
    method: 'post',
})

draftConcerns.definition = {
    methods: ["post"],
    url: '/repos/{repository}/concerns/draft',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::draftConcerns
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:18
* @route '/repos/{repository}/concerns/draft'
*/
draftConcerns.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { repository: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'slug' in args) {
        args = { repository: args.slug }
    }

    if (Array.isArray(args)) {
        args = {
            repository: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repository: typeof args.repository === 'object'
        ? args.repository.slug
        : args.repository,
    }

    return draftConcerns.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::draftConcerns
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:18
* @route '/repos/{repository}/concerns/draft'
*/
draftConcerns.post = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: draftConcerns.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::rebuildDeployments
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:93
* @route '/repos/{repository}/rebuild-deployments'
*/
export const rebuildDeployments = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rebuildDeployments.url(args, options),
    method: 'post',
})

rebuildDeployments.definition = {
    methods: ["post"],
    url: '/repos/{repository}/rebuild-deployments',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::rebuildDeployments
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:93
* @route '/repos/{repository}/rebuild-deployments'
*/
rebuildDeployments.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { repository: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'slug' in args) {
        args = { repository: args.slug }
    }

    if (Array.isArray(args)) {
        args = {
            repository: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repository: typeof args.repository === 'object'
        ? args.repository.slug
        : args.repository,
    }

    return rebuildDeployments.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryActionController::rebuildDeployments
* @see app/Http/Controllers/Repositories/RepositoryActionController.php:93
* @route '/repos/{repository}/rebuild-deployments'
*/
rebuildDeployments.post = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rebuildDeployments.url(args, options),
    method: 'post',
})

const RepositoryActionController = { showConcerns, toggleActive, rerunSetup, refreshConfig, migrateConfig, reviewOpenPrs, draftConcerns, rebuildDeployments }

export default RepositoryActionController