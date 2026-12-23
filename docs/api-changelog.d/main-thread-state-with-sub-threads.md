#### A main thread is not your turn while a sub-thread works (2026-12-22)

No new fields, so the protocol stays 1.

An idle main thread that names nothing to act on is in the state `working` while a sub-thread works, starts or waits for a free place, and `checks_running` while a sub-thread only waits for its checks. Before, it was `your_turn`. Its `stateLine` stays null, so a client shows what the sub-threads do. A thread with a line such as "Checks failed" or "Conflicts" keeps the state `your_turn`. So does one whose family has a paused queue, an open decision included, or work of a private thread that waits for the viewer to publish it.

A sub-thread that starts or waits for a free place is `working` too, with the line "Queued" while it waits. A thread that waits for its repository to be set up is `working`, not `your_turn`.

Contract fixture: `threads-children`.
