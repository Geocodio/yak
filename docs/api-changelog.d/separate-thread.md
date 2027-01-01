#### Separate threads (2026-12-27)

Additions, so the protocol stays 1.

New event type: `separate_thread`, the card of a thread of its own that the agent started from this one. It carries `key`, `state` (`starting` while files are copied, then `started`), `files` (how many went along), `missing` (the files that did not, each with its reason) and `thread` (`id`, `title`, `repo`, `visibility` and `isWaitingForRepository`, or `null` when the reader may not open that thread). Clients replace the card by `key`. The live channel sends it as a pointer only.

New optional field on a message: `startedFrom`, on the first message of such a thread, with `threadId` and `title` of the thread it came from. Both are `null` when the reader may not open that thread.
