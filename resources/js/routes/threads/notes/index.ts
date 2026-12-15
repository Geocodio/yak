import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::index
* @see app/Http/Controllers/Threads/ThreadNoteController.php:20
* @route '/threads/{thread}/notes'
*/
export const index = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(args, options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/notes',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::index
* @see app/Http/Controllers/Threads/ThreadNoteController.php:20
* @route '/threads/{thread}/notes'
*/
index.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return index.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::index
* @see app/Http/Controllers/Threads/ThreadNoteController.php:20
* @route '/threads/{thread}/notes'
*/
index.get = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::index
* @see app/Http/Controllers/Threads/ThreadNoteController.php:20
* @route '/threads/{thread}/notes'
*/
index.head = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::store
* @see app/Http/Controllers/Threads/ThreadNoteController.php:25
* @route '/threads/{thread}/notes'
*/
export const store = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/threads/{thread}/notes',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::store
* @see app/Http/Controllers/Threads/ThreadNoteController.php:25
* @route '/threads/{thread}/notes'
*/
store.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return store.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::store
* @see app/Http/Controllers/Threads/ThreadNoteController.php:25
* @route '/threads/{thread}/notes'
*/
store.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::send
* @see app/Http/Controllers/Threads/ThreadNoteController.php:34
* @route '/threads/{thread}/notes/send'
*/
export const send = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: send.url(args, options),
    method: 'post',
})

send.definition = {
    methods: ["post"],
    url: '/threads/{thread}/notes/send',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::send
* @see app/Http/Controllers/Threads/ThreadNoteController.php:34
* @route '/threads/{thread}/notes/send'
*/
send.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return send.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::send
* @see app/Http/Controllers/Threads/ThreadNoteController.php:34
* @route '/threads/{thread}/notes/send'
*/
send.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: send.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::restore
* @see app/Http/Controllers/Threads/ThreadNoteController.php:53
* @route '/threads/{thread}/notes/{noteId}/restore'
*/
export const restore = (args: { thread: string | { public_id: string }, noteId: string | number } | [thread: string | { public_id: string }, noteId: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restore.url(args, options),
    method: 'post',
})

restore.definition = {
    methods: ["post"],
    url: '/threads/{thread}/notes/{noteId}/restore',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::restore
* @see app/Http/Controllers/Threads/ThreadNoteController.php:53
* @route '/threads/{thread}/notes/{noteId}/restore'
*/
restore.url = (args: { thread: string | { public_id: string }, noteId: string | number } | [thread: string | { public_id: string }, noteId: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            noteId: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        noteId: args.noteId,
    }

    return restore.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{noteId}', parsedArgs.noteId.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::restore
* @see app/Http/Controllers/Threads/ThreadNoteController.php:53
* @route '/threads/{thread}/notes/{noteId}/restore'
*/
restore.post = (args: { thread: string | { public_id: string }, noteId: string | number } | [thread: string | { public_id: string }, noteId: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restore.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::sendNow
* @see app/Http/Controllers/Threads/ThreadNoteController.php:39
* @route '/threads/{thread}/notes/{note}/send-now'
*/
export const sendNow = (args: { thread: string | { public_id: string }, note: number | { id: number } } | [thread: string | { public_id: string }, note: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: sendNow.url(args, options),
    method: 'post',
})

sendNow.definition = {
    methods: ["post"],
    url: '/threads/{thread}/notes/{note}/send-now',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::sendNow
* @see app/Http/Controllers/Threads/ThreadNoteController.php:39
* @route '/threads/{thread}/notes/{note}/send-now'
*/
sendNow.url = (args: { thread: string | { public_id: string }, note: number | { id: number } } | [thread: string | { public_id: string }, note: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            note: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        note: typeof args.note === 'object'
        ? args.note.id
        : args.note,
    }

    return sendNow.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{note}', parsedArgs.note.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::sendNow
* @see app/Http/Controllers/Threads/ThreadNoteController.php:39
* @route '/threads/{thread}/notes/{note}/send-now'
*/
sendNow.post = (args: { thread: string | { public_id: string }, note: number | { id: number } } | [thread: string | { public_id: string }, note: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: sendNow.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::update
* @see app/Http/Controllers/Threads/ThreadNoteController.php:44
* @route '/threads/{thread}/notes/{note}'
*/
export const update = (args: { thread: string | { public_id: string }, note: number | { id: number } } | [thread: string | { public_id: string }, note: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/threads/{thread}/notes/{note}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::update
* @see app/Http/Controllers/Threads/ThreadNoteController.php:44
* @route '/threads/{thread}/notes/{note}'
*/
update.url = (args: { thread: string | { public_id: string }, note: number | { id: number } } | [thread: string | { public_id: string }, note: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            note: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        note: typeof args.note === 'object'
        ? args.note.id
        : args.note,
    }

    return update.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{note}', parsedArgs.note.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::update
* @see app/Http/Controllers/Threads/ThreadNoteController.php:44
* @route '/threads/{thread}/notes/{note}'
*/
update.patch = (args: { thread: string | { public_id: string }, note: number | { id: number } } | [thread: string | { public_id: string }, note: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::destroy
* @see app/Http/Controllers/Threads/ThreadNoteController.php:60
* @route '/threads/{thread}/notes/{note}'
*/
export const destroy = (args: { thread: string | { public_id: string }, note: number | { id: number } } | [thread: string | { public_id: string }, note: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/notes/{note}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::destroy
* @see app/Http/Controllers/Threads/ThreadNoteController.php:60
* @route '/threads/{thread}/notes/{note}'
*/
destroy.url = (args: { thread: string | { public_id: string }, note: number | { id: number } } | [thread: string | { public_id: string }, note: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            note: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        note: typeof args.note === 'object'
        ? args.note.id
        : args.note,
    }

    return destroy.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{note}', parsedArgs.note.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadNoteController::destroy
* @see app/Http/Controllers/Threads/ThreadNoteController.php:60
* @route '/threads/{thread}/notes/{note}'
*/
destroy.delete = (args: { thread: string | { public_id: string }, note: number | { id: number } } | [thread: string | { public_id: string }, note: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

const notes = {
    index: Object.assign(index, index),
    store: Object.assign(store, store),
    send: Object.assign(send, send),
    restore: Object.assign(restore, restore),
    sendNow: Object.assign(sendNow, sendNow),
    update: Object.assign(update, update),
    destroy: Object.assign(destroy, destroy),
}

export default notes