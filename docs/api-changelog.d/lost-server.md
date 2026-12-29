#### The server of a sandbox that does not answer (2026-12-29)

Additions, so the protocol stays 1.

The notice of a thread has a new kind, `server_unreachable`, and `blockedReason` has the same new value. The title and the body say what happens, so a client that does not know the kind can show both as they are. The notice also has `server`, with `name`, `lostAt` and `savedAt` (null when Yak never saved work of the thread). The app has no button for it: the thread continues by itself when the server is back.
