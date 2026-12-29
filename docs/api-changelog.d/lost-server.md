#### The server of a sandbox that does not answer (2026-12-29)

Additions, so the protocol stays 1.

The notice of a thread has a new kind, `server_unreachable`, and `blockedReason` has the same new value. The title and the body say what happens, so a client that does not know the kind can show both as they are. A research sub-thread shows the notice of its main thread, because it works in the same sandbox. The notice also has `server`, with `name`, `lostAt`, `savedAt` (null when Yak never saved work of the thread), `holdsOnlyCopy` and `onlyOwner`. `holdsOnlyCopy` is true when that sandbox has work of a private thread that is nowhere else: the body then says that a rebuild loses it. `onlyOwner` is the first name of the owner when only they may rebuild and the viewer is somebody else, and null otherwise. The app has no button for it: the thread continues by itself when the server is back.

One more kind of the `action` thread event: `changes.lost`, stored when a sandbox was given up with changes of the last turn that were not pushed. `actor` is Yak with a null `id`, and `text` is the name of the server. The task of that turn ends as failed.
