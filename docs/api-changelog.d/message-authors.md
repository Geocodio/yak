#### Message authors and shared work (2026-12-05)

Additions, so the protocol stays 1. An older app keeps working: it ignores the new keys.

New fields on thread show (`GET threads/{thread}`):

- `messages[].author`: the person who wrote the message, `{id, name, firstName, initials, avatarUrl, colour}`, or null when nobody is known. `id` is null only for a person without a Yak account (a name from Slack or Linear, or a deleted user); `name` is then the stored name. `colour` is 1 to 5, stable per person within the thread, or null for a person who has not worked in the thread. In a thread with one person `colour` is null. `avatarUrl` is the picture from the person's sign-in, else the one of their linked GitHub account, else null. `authorName` and `authorInitials` stay as they were.
- `thread.sharedWorkStartedAt`: ISO 8601 time at which a second person first worked in the thread, or null while only one person has.

Regenerated fixtures: every `thread*` fixture carries the new keys.
