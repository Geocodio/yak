#### Which versions of a shared file Yak kept, and who asked through notes (2026-12-27)

Additions, so the protocol stays 1. An older app keeps working: it ignores the new key.

New field on each entry of `sharedFiles` on thread show (`GET threads/{thread}`):

- `sharedFiles[].keptFromVersion`: the first version whose bytes Yak keeps, or null for a file that has not been saved since Yak started keeping versions.

Changed meaning, no new key: the `askedBy` lists of `sharedFiles[]`, of `firstAskedBy` and of `versions[]` now also name the authors of the notes in the note sets that the version's run answered, after the requester and the steerers and without repeats.

No fixture changes: every fixture has an empty `sharedFiles`.
