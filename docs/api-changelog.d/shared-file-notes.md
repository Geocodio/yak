#### Notes on rendered shared files (2026-12-27)

Additions, so the protocol stays 1.

A note in a note set (`messages[].noteSet.notes[]` on `GET threads/{thread}`) can now have `surface` set to `shared_file`: a note pinned to an element of a rendered HTML file that Claude shared. For such a note `path` is the file name, `side` is `file`, `startLine` and `endLine` are `0`, and `where` names the file and the element (`atlas-crm-review.html · “Meridian Clinics”`). Two keys are added, and only on a `shared_file` note: `artifactId` (the shared file's id) and `version` (the version of the file the person was looking at). A client that only knows `code` notes can show `path` and `where` as they are.

No fixture changes: no fixture has a note set.
