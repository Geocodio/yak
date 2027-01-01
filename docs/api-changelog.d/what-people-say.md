#### What people say on a pull request (2026-12-30)

Additions under spec 10.3, so the protocol stays 1.

New optional field on a row of `GET threads`: `statePerson`, the person whose comment `stateLine` is about, as `name` and `avatarUrl` (or null). The row has it only when `stateLine` is about something a person said on GitHub, such as "Sam asks you something". The app can show the picture beside the line. The line says the same in words, so an app that does not know the field loses nothing.
