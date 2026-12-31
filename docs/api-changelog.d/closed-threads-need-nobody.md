#### Closed threads need nobody, and Live Activities name private threads (2026-12-30)

The shapes are the same, so the protocol stays 1.

`needsYou` in `GET threads` no longer lists a task whose thread is closed, and `needsYouCount` and the badge leave it out. A question or a co-owner decision that was open when its thread closed waits for nobody.

A Live Activity of a private thread now carries the thread's title and `step`, with `isPrivate` false. Only a private thread that read a connection with sensitive data still sends "Private thread", an empty `step` and `isPrivate` true.

`/threads/{thread}` and `/tasks/{task}` take `if_open=1`, for a widget that can be older than the close of its thread: a closed thread then leads to the home page.
