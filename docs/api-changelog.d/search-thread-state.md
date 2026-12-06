#### State on thread search results (2026-12-06)

An addition, so the protocol stays 1. Each `thread` result of `GET /api/app/v1/search` has two new keys: `status`, the same value the thread's list row carries (`running`, `stopped`, `paused`, `blocked`, `waiting_for_repository` or `closed`), and `isPrivate`, the same boolean the list row carries (a sub-thread takes its root's). Repository and pull request results do not carry them. Which threads appear is unchanged. A client treats a `status` it does not know as absent. Both keys are absent on an older server, so a client reads them as optional.

Contract fixture: `search-threads-state`.
