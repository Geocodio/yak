#### Draft pull requests on thread show (2026-12-06)

A change to a value, so the protocol stays 1. The `state` of an entry in `pullRequests` on thread show is now `draft` for an open pull request that GitHub marks as a draft; it was `open`. Merged and closed pull requests keep their state whatever the flag says. Who sees the entry is unchanged. A client that does not know `draft` shows it as an unknown state, not as open. The iOS kit has handled `draft` since its state chip was introduced and shows a neutral chip with the server's word.

Contract fixture: `thread-pull-requests-draft`.
