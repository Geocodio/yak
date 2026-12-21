#### Stopped reviews and failed starts (2026-12-21)

Additions, so the protocol stays 1.

- `reviewStatus.stop` on `GET threads/{thread}/pull-requests`: `null`, or why Yak gave up on open items: `reason` (`returned`, `rounds`, `no_push`, `failed`, open) and `count`.
- `startFailedAt` on each sub-thread of `GET threads/{thread}/stack`: when its first start failed for good, else `null`. `POST threads/{thread}/restore/retry` on such a sub-thread starts it again with its brief.
- `stateText` of such a sub-thread is `Could not start`.

Regenerated fixtures: `stack`, `stack-child`, `stack-stopped`, `pull-requests`, `threads-children`.
