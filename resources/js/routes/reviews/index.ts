import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../wayfinder'
import views from './views'
import images from './images'
import comments from './comments'
import questions from './questions'
import app from './app'
import video from './video'
/**
* @see \App\Http\Controllers\Reviews\ReviewListController::sync
* @see app/Http/Controllers/Reviews/ReviewListController.php:37
* @route '/reviews/sync'
*/
export const sync = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: sync.url(options),
    method: 'post',
})

sync.definition = {
    methods: ["post"],
    url: '/reviews/sync',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::sync
* @see app/Http/Controllers/Reviews/ReviewListController.php:37
* @route '/reviews/sync'
*/
sync.url = (options?: RouteQueryOptions) => {
    return sync.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewListController::sync
* @see app/Http/Controllers/Reviews/ReviewListController.php:37
* @route '/reviews/sync'
*/
sync.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: sync.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewController::show
* @see app/Http/Controllers/Reviews/ReviewController.php:26
* @route '/reviews/{repoSlug}/{number}'
*/
export const show = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewController::show
* @see app/Http/Controllers/Reviews/ReviewController.php:26
* @route '/reviews/{repoSlug}/{number}'
*/
show.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return show.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewController::show
* @see app/Http/Controllers/Reviews/ReviewController.php:26
* @route '/reviews/{repoSlug}/{number}'
*/
show.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewController::show
* @see app/Http/Controllers/Reviews/ReviewController.php:26
* @route '/reviews/{repoSlug}/{number}'
*/
show.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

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

/**
* @see \App\Http\Controllers\Reviews\ReviewIssueSearchController::__invoke
* @see app/Http/Controllers/Reviews/ReviewIssueSearchController.php:20
* @route '/reviews/{repoSlug}/{number}/linear-issues'
*/
export const linearIssues = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: linearIssues.url(args, options),
    method: 'get',
})

linearIssues.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/linear-issues',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewIssueSearchController::__invoke
* @see app/Http/Controllers/Reviews/ReviewIssueSearchController.php:20
* @route '/reviews/{repoSlug}/{number}/linear-issues'
*/
linearIssues.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return linearIssues.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewIssueSearchController::__invoke
* @see app/Http/Controllers/Reviews/ReviewIssueSearchController.php:20
* @route '/reviews/{repoSlug}/{number}/linear-issues'
*/
linearIssues.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: linearIssues.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewIssueSearchController::__invoke
* @see app/Http/Controllers/Reviews/ReviewIssueSearchController.php:20
* @route '/reviews/{repoSlug}/{number}/linear-issues'
*/
linearIssues.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: linearIssues.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::viewed
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:48
* @route '/reviews/{repoSlug}/{number}/viewed'
*/
export const viewed = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: viewed.url(args, options),
    method: 'put',
})

viewed.definition = {
    methods: ["put"],
    url: '/reviews/{repoSlug}/{number}/viewed',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::viewed
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:48
* @route '/reviews/{repoSlug}/{number}/viewed'
*/
viewed.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return viewed.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::viewed
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:48
* @route '/reviews/{repoSlug}/{number}/viewed'
*/
viewed.put = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: viewed.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::submit
* @see app/Http/Controllers/Reviews/ReviewActionController.php:34
* @route '/reviews/{repoSlug}/{number}/submit'
*/
export const submit = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: submit.url(args, options),
    method: 'post',
})

submit.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/submit',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::submit
* @see app/Http/Controllers/Reviews/ReviewActionController.php:34
* @route '/reviews/{repoSlug}/{number}/submit'
*/
submit.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return submit.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::submit
* @see app/Http/Controllers/Reviews/ReviewActionController.php:34
* @route '/reviews/{repoSlug}/{number}/submit'
*/
submit.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: submit.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::ask
* @see app/Http/Controllers/Reviews/ReviewActionController.php:46
* @route '/reviews/{repoSlug}/{number}/reviewers'
*/
export const ask = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ask.url(args, options),
    method: 'post',
})

ask.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/reviewers',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::ask
* @see app/Http/Controllers/Reviews/ReviewActionController.php:46
* @route '/reviews/{repoSlug}/{number}/reviewers'
*/
ask.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return ask.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::ask
* @see app/Http/Controllers/Reviews/ReviewActionController.php:46
* @route '/reviews/{repoSlug}/{number}/reviewers'
*/
ask.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: ask.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::merge
* @see app/Http/Controllers/Reviews/ReviewActionController.php:56
* @route '/reviews/{repoSlug}/{number}/merge'
*/
export const merge = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: merge.url(args, options),
    method: 'post',
})

merge.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/merge',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::merge
* @see app/Http/Controllers/Reviews/ReviewActionController.php:56
* @route '/reviews/{repoSlug}/{number}/merge'
*/
merge.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return merge.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::merge
* @see app/Http/Controllers/Reviews/ReviewActionController.php:56
* @route '/reviews/{repoSlug}/{number}/merge'
*/
merge.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: merge.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::linkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:66
* @route '/reviews/{repoSlug}/{number}/issue'
*/
export const linkIssue = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: linkIssue.url(args, options),
    method: 'post',
})

linkIssue.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/issue',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::linkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:66
* @route '/reviews/{repoSlug}/{number}/issue'
*/
linkIssue.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return linkIssue.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::linkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:66
* @route '/reviews/{repoSlug}/{number}/issue'
*/
linkIssue.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: linkIssue.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::unlinkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:76
* @route '/reviews/{repoSlug}/{number}/issue'
*/
export const unlinkIssue = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: unlinkIssue.url(args, options),
    method: 'delete',
})

unlinkIssue.definition = {
    methods: ["delete"],
    url: '/reviews/{repoSlug}/{number}/issue',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::unlinkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:76
* @route '/reviews/{repoSlug}/{number}/issue'
*/
unlinkIssue.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return unlinkIssue.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::unlinkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:76
* @route '/reviews/{repoSlug}/{number}/issue'
*/
unlinkIssue.delete = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: unlinkIssue.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::selfReview
* @see app/Http/Controllers/Reviews/ReviewActionController.php:87
* @route '/reviews/{repoSlug}/{number}/self-review'
*/
export const selfReview = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: selfReview.url(args, options),
    method: 'post',
})

selfReview.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/self-review',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::selfReview
* @see app/Http/Controllers/Reviews/ReviewActionController.php:87
* @route '/reviews/{repoSlug}/{number}/self-review'
*/
selfReview.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return selfReview.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::selfReview
* @see app/Http/Controllers/Reviews/ReviewActionController.php:87
* @route '/reviews/{repoSlug}/{number}/self-review'
*/
selfReview.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: selfReview.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::fixes
* @see app/Http/Controllers/Reviews/ReviewActionController.php:100
* @route '/reviews/{repoSlug}/{number}/fixes'
*/
export const fixes = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: fixes.url(args, options),
    method: 'post',
})

fixes.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/fixes',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::fixes
* @see app/Http/Controllers/Reviews/ReviewActionController.php:100
* @route '/reviews/{repoSlug}/{number}/fixes'
*/
fixes.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return fixes.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::fixes
* @see app/Http/Controllers/Reviews/ReviewActionController.php:100
* @route '/reviews/{repoSlug}/{number}/fixes'
*/
fixes.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: fixes.url(args, options),
    method: 'post',
})

const reviews = {
    sync: Object.assign(sync, sync),
    views: Object.assign(views, views),
    show: Object.assign(show, show),
    files: Object.assign(files, files),
    tree: Object.assign(tree, tree),
    content: Object.assign(content, content),
    images: Object.assign(images, images),
    linearIssues: Object.assign(linearIssues, linearIssues),
    viewed: Object.assign(viewed, viewed),
    comments: Object.assign(comments, comments),
    submit: Object.assign(submit, submit),
    ask: Object.assign(ask, ask),
    merge: Object.assign(merge, merge),
    linkIssue: Object.assign(linkIssue, linkIssue),
    unlinkIssue: Object.assign(unlinkIssue, unlinkIssue),
    selfReview: Object.assign(selfReview, selfReview),
    fixes: Object.assign(fixes, fixes),
    questions: Object.assign(questions, questions),
    app: Object.assign(app, app),
    video: Object.assign(video, video),
}

export default reviews