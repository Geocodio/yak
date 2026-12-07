#### Who asked for a shared file, and whose account it runs on (2026-12-05)

Additions, so the protocol stays 1. An older app keeps working: it ignores the new keys.

New fields on thread show (`GET threads/{thread}`), on each entry of `sharedFiles`:

- `sharedFiles[].askedBy`: the people who asked for the file's latest version, the requester first and then the people who steered that run, as `{id, name, firstName, initials, avatarUrl, colour}`. Empty when the thread was not shared at the time, or when the version predates this field.
- `sharedFiles[].firstAskedBy`: the same for the file's first version.
- `sharedFiles[].versions[].askedBy`: the same for that version.

New fields on the thread environment (`GET threads/{thread}/environment`), inside `account`:

- `account.ownerName`: the full name of the person whose Claude account it is, or null for an account that belongs to the team, and null while only one person has worked in the thread.
- `account.isShared`: true once a second person has worked in the thread.
