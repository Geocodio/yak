#### Earlier research reports on the thread (2026-12-14)

An addition, so the protocol stays 1.

`researchReport` on `GET threads/{thread}` has a new key `earlier`: the reports that a newer one replaced, oldest first, each with the same keys as `researchReport` except `earlier`. A client shows each one after the event in its `afterSequence`. The list is empty for a thread with one report.
