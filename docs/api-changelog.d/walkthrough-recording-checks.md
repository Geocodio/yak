#### Checks of a walkthrough recording (2026-12-20)

Additions, so the protocol stays 1.

`walkthrough` in `GET threads/{thread}` has two new keys. `recordingStartedAt` is the time the running recording turn started as an ISO 8601 string, and `null` while no recording runs. `recordingSteps` is the list of checks that recording keeps, each `{title, state}` with `state` one of `pending`, `active`, `done`; it is empty while no recording runs. A title that ends in `(fixed)` is a check that needed a fix before it passed. The list is the recording's own: the steps of the coding turn before it are cleared when the recording starts.

A thread whose latest recording ended with failing checks reads as failed in the thread list, with the detail `Walkthrough checks still fail`. While a recording turn runs, the thread's state line says `Recording walkthrough`.
