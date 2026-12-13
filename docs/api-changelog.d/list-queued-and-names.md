#### Short names and waiting threads in the thread list (2026-12-13)

Additions, the protocol stays 1. A thread row in `GET threads` has `isQueued`, a boolean: the thread waits for a free sandbox or for its turn on an account, and goes on by itself. Such a row no longer carries `needsYouReason: "blocked"`, because nobody has to act.

A sub-thread row has `name`, the short name of its part of the work, such as "Website". Show it where the full `title` does not fit. The label of a main thread whose sub-thread asks a question uses the same name: "Website asks you".
