#### Repository setup failure on the start screen (2026-12-17)

An addition, so the protocol stays 1. Each row of `repos` in `GET threads/new` has `setupFailure`: why the repository's last setup failed, in plain words, or null unless `setupStatus` is `failed`. A repository whose setup failed no longer refuses a new thread: `POST threads` queues a fresh setup and the thread waits for it with the `waiting_for_repository` block, as it does while setup runs.
