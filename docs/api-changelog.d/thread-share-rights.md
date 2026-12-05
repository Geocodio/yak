#### People a private thread is shared with can take part (2026-12-05)

No new fields, so the protocol stays 1. A change in who may act.

A person a private thread is shared with has the same rights as a teammate on a team thread. `canDrive` is true for them, and the drive routes no longer answer `403 forbidden` to them. Only `PUT threads/{thread}/share` stays with the owner, and so does opening one of the thread's shared files to the whole team on a private thread (`PUT threads/{thread}/files/{sharedFile}/team-share` answers `403` to anyone else there).

The contract fixture `task-read-only` is renamed `task-shared-person` and now shows `canDrive: true`.
