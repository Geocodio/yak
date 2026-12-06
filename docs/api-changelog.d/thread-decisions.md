#### Decisions in a thread (2026-12-30)

Additions, so the protocol stays 1.

`GET` and `PUT notifications` carry a new event key `decision` next to the others. It is on by default. A push with this event says that a decision is open about a request of yours, or who settled it, and goes to the first and the second requester of the decision, never to the person who acted. The contract fixtures `notifications` and `notifications-updated` gain the `decision` key.

A thread queue paused for a decision reads `decision` as its pause reason on the web; the app has no queue route, so nothing in the app API changes for it.
