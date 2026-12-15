#### Queued thread actions (2026-12-15)

No request waits on GitHub, a sandbox or a push any more, so these actions answer at once and finish in the background. Each answers 202 with the same fields as before, as far as they are known, and a `run` object (`id`, `kind`, `status` of `pending`, `done` or `failed`, `message`, `result`, `startedAt`, `finishedAt`). New endpoint `GET action-runs/{id}` answers the run (same fields as `run`) to the person who started it and to anyone who may view its thread, so a client can poll until `status` is `done` or `failed`; the thread's realtime event also fires when the work changes the thread.

Moved to a queued run:

- `POST threads/{id}/retry`, `POST threads/{id}/request-review`, `POST tasks/{id}/retry`, `POST tasks/{id}/rerun-review`: 202 `{status: "queued", run}`.
- `POST threads/{id}/co-owner/{approve,reject,request-changes,withdraw}` and `POST tasks/{id}/co-owner/{...}`: 202 `{status: "queued", run}`.
- `POST threads/{id}/co-owner/{tag,decline}` and `POST tasks/{id}/co-owner/{tag,decline}`: 202 `{status: "queued", run}`.
- `POST threads/{id}/close`: 202 with the list row and a `run`. The row's `status` is `closing` while the close runs, in this answer and in every thread list, and turns `closed` when the run is done. A failed or stale close shows the thread's own status again.
- `DELETE threads/{id}`: 202 `{id, status: "deleting", run}` instead of `status: "deleted"`. The run belongs to the person, because the thread is gone when it ends; its `result.redirectTo` says where to go.
- `POST threads/{id}/pull-request`: 202 `{status: "opening", run}` as before plus `run`; 200 `open` or `held` stays for a settled thread.

What used to be a refusal answered by the request is now a `failed` run whose `result.reason` holds the old error code (`task_not_retryable`, `already_resolved`, `not_requester`, `no_write_access`, `not_found`, `sandbox_unavailable` and so on) and whose `message` is a fixed sentence. Validation errors (422), a missing or hidden thread (404) and a closed thread (409 `thread_closed`) still answer at once.

`GET .../co-owner/candidates` answers the same `candidates` and `isComplete`, plus `state` (`loading`, `ready`, `refreshing` or `unreachable`) while GitHub is read in the background. `coOwner.viewer.access` can be `checking` while the permission is read.

Contract fixtures: `task-co-owner-*`, `task-retry`, `task-rerun-review`, `thread-close`, `thread-deleted`, `pull-request-opening`.
