#### Team share of a shared file (2026-12-06)

An addition, so the protocol stays 1. `PUT /api/app/v1/threads/{thread}/files/{sharedFile}/team-share` with `{"shared": true|false}` opens or closes one shared file to every signed-in user, as the web does. `{sharedFile}` is the `id` of an entry in `sharedFiles` of the thread show. It answers `{"id": "<the same id>", "sharedWithTeam": true|false}`. A thread the viewer cannot see, or a file that is not one of the thread's shared files, answers 404; on a private thread anyone but the owner, a person it is shared with included, answers 403 `forbidden`; a body without a boolean `shared` answers 422 with `details.errors.shared`. The route is throttled in the `app-composer` bucket, the same per-device budget as sending a message.

Contract fixture: `thread-file-team-share`.
