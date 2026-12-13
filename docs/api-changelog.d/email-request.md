#### Email requests read as an email (2026-12-13)

The first message of a thread that started from an email has a new key `email`: `{ noteHtml, forwarded: { from, date, subject, bodyHtml } | null }`. The note comes first and the forwarded mail is its own block, both with real line breaks and lists. `text` and `bodyHtml` keep their keys; for an email `bodyHtml` now keeps the line breaks and lists too. Every other message has no `email` key.

Images the mail placed in its text are now numbered (`[Image #1]` in the text, `reference` on the attachment); an image the text does not mention stays an attachment with no reference.

`POST threads/{thread}/repository-answer` still takes `repo`. The web card also sends `repos` (a list, the first is primary, the others join as changes); the app may keep sending `repo`.

A thread's `title` can now change after the thread starts: Yak writes a short title when work starts and again when a plan is proposed, unless a person typed one.
