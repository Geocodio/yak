import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::files
* @see app/Http/Controllers/Api/Mac/MacRunController.php:24
* @route '/api/mac/v1/runs/{run}/files'
*/
export const files = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: files.url(args, options),
    method: 'get',
})

files.definition = {
    methods: ["get","head"],
    url: '/api/mac/v1/runs/{run}/files',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::files
* @see app/Http/Controllers/Api/Mac/MacRunController.php:24
* @route '/api/mac/v1/runs/{run}/files'
*/
files.url = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { run: args }
    }

    if (Array.isArray(args)) {
        args = {
            run: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        run: args.run,
    }

    return files.definition.url
            .replace('{run}', parsedArgs.run.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::files
* @see app/Http/Controllers/Api/Mac/MacRunController.php:24
* @route '/api/mac/v1/runs/{run}/files'
*/
files.get = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: files.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::files
* @see app/Http/Controllers/Api/Mac/MacRunController.php:24
* @route '/api/mac/v1/runs/{run}/files'
*/
files.head = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: files.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::log
* @see app/Http/Controllers/Api/Mac/MacRunController.php:29
* @route '/api/mac/v1/runs/{run}/log'
*/
export const log = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: log.url(args, options),
    method: 'post',
})

log.definition = {
    methods: ["post"],
    url: '/api/mac/v1/runs/{run}/log',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::log
* @see app/Http/Controllers/Api/Mac/MacRunController.php:29
* @route '/api/mac/v1/runs/{run}/log'
*/
log.url = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { run: args }
    }

    if (Array.isArray(args)) {
        args = {
            run: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        run: args.run,
    }

    return log.definition.url
            .replace('{run}', parsedArgs.run.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::log
* @see app/Http/Controllers/Api/Mac/MacRunController.php:29
* @route '/api/mac/v1/runs/{run}/log'
*/
log.post = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: log.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::results
* @see app/Http/Controllers/Api/Mac/MacRunController.php:37
* @route '/api/mac/v1/runs/{run}/results'
*/
export const results = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: results.url(args, options),
    method: 'post',
})

results.definition = {
    methods: ["post"],
    url: '/api/mac/v1/runs/{run}/results',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::results
* @see app/Http/Controllers/Api/Mac/MacRunController.php:37
* @route '/api/mac/v1/runs/{run}/results'
*/
results.url = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { run: args }
    }

    if (Array.isArray(args)) {
        args = {
            run: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        run: args.run,
    }

    return results.definition.url
            .replace('{run}', parsedArgs.run.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::results
* @see app/Http/Controllers/Api/Mac/MacRunController.php:37
* @route '/api/mac/v1/runs/{run}/results'
*/
results.post = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: results.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::finish
* @see app/Http/Controllers/Api/Mac/MacRunController.php:45
* @route '/api/mac/v1/runs/{run}/finish'
*/
export const finish = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: finish.url(args, options),
    method: 'post',
})

finish.definition = {
    methods: ["post"],
    url: '/api/mac/v1/runs/{run}/finish',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::finish
* @see app/Http/Controllers/Api/Mac/MacRunController.php:45
* @route '/api/mac/v1/runs/{run}/finish'
*/
finish.url = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { run: args }
    }

    if (Array.isArray(args)) {
        args = {
            run: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        run: args.run,
    }

    return finish.definition.url
            .replace('{run}', parsedArgs.run.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\Mac\MacRunController::finish
* @see app/Http/Controllers/Api/Mac/MacRunController.php:45
* @route '/api/mac/v1/runs/{run}/finish'
*/
finish.post = (args: { run: string | number } | [run: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: finish.url(args, options),
    method: 'post',
})

const runs = {
    files: Object.assign(files, files),
    log: Object.assign(log, log),
    results: Object.assign(results, results),
    finish: Object.assign(finish, finish),
}

export default runs