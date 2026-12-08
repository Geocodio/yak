#### Notes on the work in a thread (2026-12-26)

Additions, so the protocol stays 1.

People can pin notes to lines of a diff or a source file in the web page and send them to Claude as one request. Each item of `messages` on `GET threads/{thread}` has a new `noteSet` field: null for every message that is not a note set, otherwise `{notes}`. Each note is `{id, number, surface, path, side, startLine, endLine, where, quote, body, author}`: `number` is the note's number in the thread, `surface` is `code`, `side` is `old`, `new` or `file`, `where` is the place in words (the file name and the lines, such as `DealCard.tsx, lines 22 to 24`), `quote` is the first line of the pinned range cut to 80 characters, and `author` is a person reference that is set only in a thread with shared work. The card appears on the message of a set that already runs and on the message of a set that waits in the queue. A note set waits in the queue and never steers the running turn, so its queue entry has `mode: "queue"` and `canEditText: false`.

A new thread event type `notes.changed` has an empty `data`. It is live only: it appears in broadcasts and never in catch-up or in `GET events/{sequence}`. Clients that do not know the type ignore it. There is no app route for notes.

Regenerated fixtures: `thread`, `thread-attachments`, `thread-co-owner`, `thread-finished`, `thread-question`, `thread-repository-question`, `thread-review`, `thread-stopped`, `thread-with-changes`, `thread-with-pull-request`.
