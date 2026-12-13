#### Commits of a private thread that wait for the owner (2026-12-13)

An addition, so the protocol stays 1.

`notice.kind` on `GET threads/{thread}` has a new value, `publish_held`, while commits of a private thread wait in its sandbox. On the main thread `title` asks for the whole family, for example "Publish 3 branches to GitHub?", and the new optional key `canPublish` is `true`. `POST threads/{thread}/pull-request` with `acknowledged_private_publish: true` then pushes every branch and opens the pull requests. It answers `status: opening`, also when the main thread has no changes of its own. On a sub-thread `canPublish` is `false` and `body` says that the main thread asks. Clients that do not know the kind can show `title` and `body` as they are.

Only the owner of a private thread can give that first confirmation. For a person the thread is shared with, `canOpenPullRequest` is `false` until then and the route answers 409 `owner_publishes`. After it, both work for everybody who takes part, as before.

`POST threads/{thread}/terminal-sessions` has a new error code, `push_right_held` (503): the GitHub token that pushes could not be taken out of the sandbox of such a thread, so no shell opens. `message` says it in one sentence, and the same request can be sent again after a minute.
