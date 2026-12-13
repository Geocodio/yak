#### Pull request numbers and failures in the thread list (2026-12-13)

Additions, so the protocol stays 1.

Every row of `GET threads` has three new keys. `pullRequests` lists the pull requests of the thread and, on a main thread, of its sub-threads in merge order, each as `{number, url, state, ciStatus, repo, additions, deletions, changedFiles}` (`state` is `open`, `draft`, `merged` or `closed`; `ciStatus` is `pending`, `passing`, `failing` or `none`). `isFailed` is true while the latest task of an open thread failed. `failureCount` is how many threads of the same title that row stands for, 1 when it stands for one.

What counts as `needsYouReason` is narrower: a question only for the person it is for, a blocked thread only for its owner, and a failure only for the person who drives the thread (a sub-thread after two tries). Other failures show `isFailed` with no reason. Threads that failed with the same title are one row. The `review` filter also lists the open pull requests of closed threads. The count of lines and files of a thread is the one of its open pull request on GitHub when there is one.

Fixtures `threads.json`, `threads-children.json` and `threads-review.json` carry the new keys.
