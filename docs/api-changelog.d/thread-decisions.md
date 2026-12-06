#### Decisions in a thread (2026-12-30)

Additions, so the protocol stays 1.

`GET` and `PUT notifications` carry a new event key `decision` next to the others. It is on by default. A push with this event says that a decision is open about a request of yours, or who settled it, and goes to the first and the second requester of the decision, never to the person who acted. The contract fixtures `notifications` and `notifications-updated` gain the `decision` key.

A thread queue paused for a decision reads `decision` as its pause reason on the web; the app has no queue route, so nothing in the app API changes for it.

Each item of `messages` on `GET threads/{thread}` has a new `decision` field: null for every message that did not wait on a decision, otherwise `{id, role}`. `id` is the decision's id and `role` is `request` for a request that was held on a decision and then started, `both` for the request that builds two variants, and `pick` or `mix` for the request that settles them. A client that does not know the field ignores it. The contract fixtures `thread`, `thread-attachments`, `thread-co-owner`, `thread-finished`, `thread-question`, `thread-repository-question`, `thread-review`, `thread-stopped`, `thread-with-changes` and `thread-with-pull-request` gain `"decision": null` on their messages.
