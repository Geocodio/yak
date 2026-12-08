#### Notes on the running app (2026-12-29)

Additions, so the protocol stays 1.

A note in a note set (`messages[].noteSet.notes[]` on `GET threads/{thread}`) can now have `surface` set to `app`: a note pinned to an element of the thread's running app in the Preview tab. For such a note `path` is the page path (for example `/contacts/northwind`), `side` is `file`, `startLine` and `endLine` are `0`, and `where` reads `Running app · “quote”`, or `Running app · li element` when the element has no text. No key is added. A client that only knows `code` notes can show `path` and `where` as they are.

No fixture changes: no fixture has a note set.
