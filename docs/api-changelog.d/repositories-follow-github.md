#### Repositories follow GitHub (2026-12-22)

No new keys, so the protocol stays 1.

Every answer now holds only what belongs to repositories that the person can open on GitHub. `GET threads`, `GET threads/new`, `GET search` and the existing-work lists leave the others out, and an id of one answers `not_found`, like an id that does not exist. Somebody who has not connected GitHub gets no repositories, so `repos` in `GET threads/new` is empty: a client then says that they connect GitHub in Yak in a browser.

`POST threads` refuses a repository that the person cannot open with a validation error on `repo`.
