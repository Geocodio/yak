import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults, validateParameters } from './../wayfinder'
/**
* @see \Laravel\Fortify\Http\Controllers\AuthenticatedSessionController::logout
* @see vendor/laravel/fortify/src/Http/Controllers/AuthenticatedSessionController.php:100
* @route '/logout'
*/
export const logout = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: logout.url(options),
    method: 'post',
})

logout.definition = {
    methods: ["post"],
    url: '/logout',
} satisfies RouteDefinition<["post"]>

/**
* @see \Laravel\Fortify\Http\Controllers\AuthenticatedSessionController::logout
* @see vendor/laravel/fortify/src/Http/Controllers/AuthenticatedSessionController.php:100
* @route '/logout'
*/
logout.url = (options?: RouteQueryOptions) => {
    return logout.definition.url + queryParams(options)
}

/**
* @see \Laravel\Fortify\Http\Controllers\AuthenticatedSessionController::logout
* @see vendor/laravel/fortify/src/Http/Controllers/AuthenticatedSessionController.php:100
* @route '/logout'
*/
logout.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: logout.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Home\HomeController::__invoke
* @see app/Http/Controllers/Home/HomeController.php:21
* @route '/'
*/
export const home = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: home.url(options),
    method: 'get',
})

home.definition = {
    methods: ["get","head"],
    url: '/',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Home\HomeController::__invoke
* @see app/Http/Controllers/Home/HomeController.php:21
* @route '/'
*/
home.url = (options?: RouteQueryOptions) => {
    return home.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Home\HomeController::__invoke
* @see app/Http/Controllers/Home/HomeController.php:21
* @route '/'
*/
home.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: home.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Home\HomeController::__invoke
* @see app/Http/Controllers/Home/HomeController.php:21
* @route '/'
*/
home.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: home.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\InstallScriptController::__invoke
* @see app/Http/Controllers/InstallScriptController.php:13
* @route '/install'
*/
export const install = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: install.url(options),
    method: 'get',
})

install.definition = {
    methods: ["get","head"],
    url: '/install',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\InstallScriptController::__invoke
* @see app/Http/Controllers/InstallScriptController.php:13
* @route '/install'
*/
install.url = (options?: RouteQueryOptions) => {
    return install.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\InstallScriptController::__invoke
* @see app/Http/Controllers/InstallScriptController.php:13
* @route '/install'
*/
install.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: install.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\InstallScriptController::__invoke
* @see app/Http/Controllers/InstallScriptController.php:13
* @route '/install'
*/
install.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: install.url(options),
    method: 'head',
})

/**
* @see routes/web.php:237
* @route '/letmein'
*/
export const letmein = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: letmein.url(options),
    method: 'get',
})

letmein.definition = {
    methods: ["get","head"],
    url: '/letmein',
} satisfies RouteDefinition<["get","head"]>

/**
* @see routes/web.php:237
* @route '/letmein'
*/
letmein.url = (options?: RouteQueryOptions) => {
    return letmein.definition.url + queryParams(options)
}

/**
* @see routes/web.php:237
* @route '/letmein'
*/
letmein.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: letmein.url(options),
    method: 'get',
})

/**
* @see routes/web.php:237
* @route '/letmein'
*/
letmein.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: letmein.url(options),
    method: 'head',
})

/**
* @see \Illuminate\Routing\ViewController::__invoke
* @see vendor/laravel/framework/src/Illuminate/Routing/ViewController.php:32
* @route '/login'
*/
export const login = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: login.url(options),
    method: 'get',
})

login.definition = {
    methods: ["get","head"],
    url: '/login',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \Illuminate\Routing\ViewController::__invoke
* @see vendor/laravel/framework/src/Illuminate/Routing/ViewController.php:32
* @route '/login'
*/
login.url = (options?: RouteQueryOptions) => {
    return login.definition.url + queryParams(options)
}

/**
* @see \Illuminate\Routing\ViewController::__invoke
* @see vendor/laravel/framework/src/Illuminate/Routing/ViewController.php:32
* @route '/login'
*/
login.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: login.url(options),
    method: 'get',
})

/**
* @see \Illuminate\Routing\ViewController::__invoke
* @see vendor/laravel/framework/src/Illuminate/Routing/ViewController.php:32
* @route '/login'
*/
login.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: login.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Tasks\TaskRedirectController::tasks
* @see app/Http/Controllers/Tasks/TaskRedirectController.php:118
* @route '/tasks'
*/
export const tasks = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: tasks.url(options),
    method: 'get',
})

tasks.definition = {
    methods: ["get","head"],
    url: '/tasks',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Tasks\TaskRedirectController::tasks
* @see app/Http/Controllers/Tasks/TaskRedirectController.php:118
* @route '/tasks'
*/
tasks.url = (options?: RouteQueryOptions) => {
    return tasks.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Tasks\TaskRedirectController::tasks
* @see app/Http/Controllers/Tasks/TaskRedirectController.php:118
* @route '/tasks'
*/
tasks.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: tasks.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Tasks\TaskRedirectController::tasks
* @see app/Http/Controllers/Tasks/TaskRedirectController.php:118
* @route '/tasks'
*/
tasks.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: tasks.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\CostDashboardController::__invoke
* @see app/Http/Controllers/CostDashboardController.php:27
* @route '/costs'
*/
export const costs = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: costs.url(options),
    method: 'get',
})

costs.definition = {
    methods: ["get","head"],
    url: '/costs',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\CostDashboardController::__invoke
* @see app/Http/Controllers/CostDashboardController.php:27
* @route '/costs'
*/
costs.url = (options?: RouteQueryOptions) => {
    return costs.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\CostDashboardController::__invoke
* @see app/Http/Controllers/CostDashboardController.php:27
* @route '/costs'
*/
costs.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: costs.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\CostDashboardController::__invoke
* @see app/Http/Controllers/CostDashboardController.php:27
* @route '/costs'
*/
costs.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: costs.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\UsageLimitsController::__invoke
* @see app/Http/Controllers/UsageLimitsController.php:17
* @route '/usage'
*/
export const usage = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: usage.url(options),
    method: 'get',
})

usage.definition = {
    methods: ["get","head"],
    url: '/usage',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\UsageLimitsController::__invoke
* @see app/Http/Controllers/UsageLimitsController.php:17
* @route '/usage'
*/
usage.url = (options?: RouteQueryOptions) => {
    return usage.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\UsageLimitsController::__invoke
* @see app/Http/Controllers/UsageLimitsController.php:17
* @route '/usage'
*/
usage.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: usage.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\UsageLimitsController::__invoke
* @see app/Http/Controllers/UsageLimitsController.php:17
* @route '/usage'
*/
usage.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: usage.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\AnalyticsController::__invoke
* @see app/Http/Controllers/AnalyticsController.php:15
* @route '/analytics'
*/
export const analytics = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: analytics.url(options),
    method: 'get',
})

analytics.definition = {
    methods: ["get","head"],
    url: '/analytics',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\AnalyticsController::__invoke
* @see app/Http/Controllers/AnalyticsController.php:15
* @route '/analytics'
*/
analytics.url = (options?: RouteQueryOptions) => {
    return analytics.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\AnalyticsController::__invoke
* @see app/Http/Controllers/AnalyticsController.php:15
* @route '/analytics'
*/
analytics.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: analytics.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\AnalyticsController::__invoke
* @see app/Http/Controllers/AnalyticsController.php:15
* @route '/analytics'
*/
analytics.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: analytics.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Repositories\RepositoryController::repos
* @see app/Http/Controllers/Repositories/RepositoryController.php:35
* @route '/repos'
*/
export const repos = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: repos.url(options),
    method: 'get',
})

repos.definition = {
    methods: ["get","head"],
    url: '/repos',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryController::repos
* @see app/Http/Controllers/Repositories/RepositoryController.php:35
* @route '/repos'
*/
repos.url = (options?: RouteQueryOptions) => {
    return repos.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryController::repos
* @see app/Http/Controllers/Repositories/RepositoryController.php:35
* @route '/repos'
*/
repos.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: repos.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Repositories\RepositoryController::repos
* @see app/Http/Controllers/Repositories/RepositoryController.php:35
* @route '/repos'
*/
repos.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: repos.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\ObservationController::__invoke
* @see app/Http/Controllers/ObservationController.php:23
* @route '/observations'
*/
export const observations = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: observations.url(options),
    method: 'get',
})

observations.definition = {
    methods: ["get","head"],
    url: '/observations',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ObservationController::__invoke
* @see app/Http/Controllers/ObservationController.php:23
* @route '/observations'
*/
observations.url = (options?: RouteQueryOptions) => {
    return observations.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\ObservationController::__invoke
* @see app/Http/Controllers/ObservationController.php:23
* @route '/observations'
*/
observations.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: observations.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ObservationController::__invoke
* @see app/Http/Controllers/ObservationController.php:23
* @route '/observations'
*/
observations.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: observations.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Ideas\IdeaController::__invoke
* @see app/Http/Controllers/Ideas/IdeaController.php:23
* @route '/ideas'
*/
export const ideas = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: ideas.url(options),
    method: 'get',
})

ideas.definition = {
    methods: ["get","head"],
    url: '/ideas',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Ideas\IdeaController::__invoke
* @see app/Http/Controllers/Ideas/IdeaController.php:23
* @route '/ideas'
*/
ideas.url = (options?: RouteQueryOptions) => {
    return ideas.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Ideas\IdeaController::__invoke
* @see app/Http/Controllers/Ideas/IdeaController.php:23
* @route '/ideas'
*/
ideas.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: ideas.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Ideas\IdeaController::__invoke
* @see app/Http/Controllers/Ideas/IdeaController.php:23
* @route '/ideas'
*/
ideas.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: ideas.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\YakUpdateController::__invoke
* @see app/Http/Controllers/YakUpdateController.php:13
* @route '/yak-update'
*/
export const yakUpdate = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: yakUpdate.url(options),
    method: 'get',
})

yakUpdate.definition = {
    methods: ["get","head"],
    url: '/yak-update',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\YakUpdateController::__invoke
* @see app/Http/Controllers/YakUpdateController.php:13
* @route '/yak-update'
*/
yakUpdate.url = (options?: RouteQueryOptions) => {
    return yakUpdate.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\YakUpdateController::__invoke
* @see app/Http/Controllers/YakUpdateController.php:13
* @route '/yak-update'
*/
yakUpdate.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: yakUpdate.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\YakUpdateController::__invoke
* @see app/Http/Controllers/YakUpdateController.php:13
* @route '/yak-update'
*/
yakUpdate.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: yakUpdate.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\ChangelogController::changelog
* @see app/Http/Controllers/ChangelogController.php:20
* @route '/changelog'
*/
export const changelog = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: changelog.url(options),
    method: 'get',
})

changelog.definition = {
    methods: ["get","head"],
    url: '/changelog',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ChangelogController::changelog
* @see app/Http/Controllers/ChangelogController.php:20
* @route '/changelog'
*/
changelog.url = (options?: RouteQueryOptions) => {
    return changelog.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\ChangelogController::changelog
* @see app/Http/Controllers/ChangelogController.php:20
* @route '/changelog'
*/
changelog.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: changelog.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ChangelogController::changelog
* @see app/Http/Controllers/ChangelogController.php:20
* @route '/changelog'
*/
changelog.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: changelog.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\HealthController::health
* @see app/Http/Controllers/HealthController.php:39
* @route '/health'
*/
export const health = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: health.url(options),
    method: 'get',
})

health.definition = {
    methods: ["get","head"],
    url: '/health',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\HealthController::health
* @see app/Http/Controllers/HealthController.php:39
* @route '/health'
*/
health.url = (options?: RouteQueryOptions) => {
    return health.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\HealthController::health
* @see app/Http/Controllers/HealthController.php:39
* @route '/health'
*/
health.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: health.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\HealthController::health
* @see app/Http/Controllers/HealthController.php:39
* @route '/health'
*/
health.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: health.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\SystemController::__invoke
* @see app/Http/Controllers/SystemController.php:30
* @route '/system/{path?}'
*/
export const system = (args?: { path?: string | number } | [path: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: system.url(args, options),
    method: 'get',
})

system.definition = {
    methods: ["get","head"],
    url: '/system/{path?}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\SystemController::__invoke
* @see app/Http/Controllers/SystemController.php:30
* @route '/system/{path?}'
*/
system.url = (args?: { path?: string | number } | [path: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { path: args }
    }

    if (Array.isArray(args)) {
        args = {
            path: args[0],
        }
    }

    args = applyUrlDefaults(args)

    validateParameters(args, [
        "path",
    ])

    const parsedArgs = {
        path: args?.path,
    }

    return system.definition.url
            .replace('{path?}', parsedArgs.path?.toString() ?? '')
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\SystemController::__invoke
* @see app/Http/Controllers/SystemController.php:30
* @route '/system/{path?}'
*/
system.get = (args?: { path?: string | number } | [path: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: system.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\SystemController::__invoke
* @see app/Http/Controllers/SystemController.php:30
* @route '/system/{path?}'
*/
system.head = (args?: { path?: string | number } | [path: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: system.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\ChannelController::__invoke
* @see app/Http/Controllers/ChannelController.php:71
* @route '/channels'
*/
export const channels = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: channels.url(options),
    method: 'get',
})

channels.definition = {
    methods: ["get","head"],
    url: '/channels',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ChannelController::__invoke
* @see app/Http/Controllers/ChannelController.php:71
* @route '/channels'
*/
channels.url = (options?: RouteQueryOptions) => {
    return channels.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\ChannelController::__invoke
* @see app/Http/Controllers/ChannelController.php:71
* @route '/channels'
*/
channels.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: channels.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ChannelController::__invoke
* @see app/Http/Controllers/ChannelController.php:71
* @route '/channels'
*/
channels.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: channels.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\SkillController::skills
* @see app/Http/Controllers/SkillController.php:28
* @route '/skills'
*/
export const skills = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: skills.url(options),
    method: 'get',
})

skills.definition = {
    methods: ["get","head"],
    url: '/skills',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\SkillController::skills
* @see app/Http/Controllers/SkillController.php:28
* @route '/skills'
*/
skills.url = (options?: RouteQueryOptions) => {
    return skills.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\SkillController::skills
* @see app/Http/Controllers/SkillController.php:28
* @route '/skills'
*/
skills.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: skills.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\SkillController::skills
* @see app/Http/Controllers/SkillController.php:28
* @route '/skills'
*/
skills.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: skills.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\McpServerController::mcp
* @see app/Http/Controllers/Settings/McpServerController.php:14
* @route '/mcp'
*/
export const mcp = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: mcp.url(options),
    method: 'get',
})

mcp.definition = {
    methods: ["get","head"],
    url: '/mcp',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\McpServerController::mcp
* @see app/Http/Controllers/Settings/McpServerController.php:14
* @route '/mcp'
*/
mcp.url = (options?: RouteQueryOptions) => {
    return mcp.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\McpServerController::mcp
* @see app/Http/Controllers/Settings/McpServerController.php:14
* @route '/mcp'
*/
mcp.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: mcp.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\McpServerController::mcp
* @see app/Http/Controllers/Settings/McpServerController.php:14
* @route '/mcp'
*/
mcp.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: mcp.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\PromptController::prompts
* @see app/Http/Controllers/PromptController.php:26
* @route '/prompts'
*/
export const prompts = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: prompts.url(options),
    method: 'get',
})

prompts.definition = {
    methods: ["get","head"],
    url: '/prompts',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\PromptController::prompts
* @see app/Http/Controllers/PromptController.php:26
* @route '/prompts'
*/
prompts.url = (options?: RouteQueryOptions) => {
    return prompts.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\PromptController::prompts
* @see app/Http/Controllers/PromptController.php:26
* @route '/prompts'
*/
prompts.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: prompts.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\PromptController::prompts
* @see app/Http/Controllers/PromptController.php:26
* @route '/prompts'
*/
prompts.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: prompts.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::reviews
* @see app/Http/Controllers/Reviews/ReviewListController.php:21
* @route '/reviews'
*/
export const reviews = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: reviews.url(options),
    method: 'get',
})

reviews.definition = {
    methods: ["get","head"],
    url: '/reviews',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::reviews
* @see app/Http/Controllers/Reviews/ReviewListController.php:21
* @route '/reviews'
*/
reviews.url = (options?: RouteQueryOptions) => {
    return reviews.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::reviews
* @see app/Http/Controllers/Reviews/ReviewListController.php:21
* @route '/reviews'
*/
reviews.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: reviews.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::reviews
* @see app/Http/Controllers/Reviews/ReviewListController.php:21
* @route '/reviews'
*/
reviews.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: reviews.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\PrReviews\PrReviewFeedbackController::__invoke
* @see app/Http/Controllers/PrReviews/PrReviewFeedbackController.php:29
* @route '/pr-reviews'
*/
export const prReviews = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: prReviews.url(options),
    method: 'get',
})

prReviews.definition = {
    methods: ["get","head"],
    url: '/pr-reviews',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\PrReviews\PrReviewFeedbackController::__invoke
* @see app/Http/Controllers/PrReviews/PrReviewFeedbackController.php:29
* @route '/pr-reviews'
*/
prReviews.url = (options?: RouteQueryOptions) => {
    return prReviews.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\PrReviews\PrReviewFeedbackController::__invoke
* @see app/Http/Controllers/PrReviews/PrReviewFeedbackController.php:29
* @route '/pr-reviews'
*/
prReviews.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: prReviews.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\PrReviews\PrReviewFeedbackController::__invoke
* @see app/Http/Controllers/PrReviews/PrReviewFeedbackController.php:29
* @route '/pr-reviews'
*/
prReviews.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: prReviews.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Deployments\DeploymentController::deployments
* @see app/Http/Controllers/Deployments/DeploymentController.php:33
* @route '/deployments'
*/
export const deployments = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: deployments.url(options),
    method: 'get',
})

deployments.definition = {
    methods: ["get","head"],
    url: '/deployments',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Deployments\DeploymentController::deployments
* @see app/Http/Controllers/Deployments/DeploymentController.php:33
* @route '/deployments'
*/
deployments.url = (options?: RouteQueryOptions) => {
    return deployments.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Deployments\DeploymentController::deployments
* @see app/Http/Controllers/Deployments/DeploymentController.php:33
* @route '/deployments'
*/
deployments.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: deployments.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Deployments\DeploymentController::deployments
* @see app/Http/Controllers/Deployments/DeploymentController.php:33
* @route '/deployments'
*/
deployments.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: deployments.url(options),
    method: 'head',
})

