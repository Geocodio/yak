#### Comments in a thread and the mention push (2026-12-08)

Additions, so the protocol stays 1.

People can leave a comment for the team in a thread. A new thread event type `comment` carries it. Its `data` is `{id, author, html, mentions, isFirst}`: `id` is the comment's id, `author` is a person reference, `html` is the rendered comment with each mentioned name marked, `mentions` is a list of person references for the teammates the comment mentions, and `isFirst` is true on the thread's first comment (clients show a one-time note that Claude reads comments as context and does not act on them). The event appears in broadcasts, in catch-up and in `GET events/{sequence}`. Clients that do not know the type ignore it. A comment never starts, steers or queues a turn, and Claude never acts on one. There is no app route for writing a comment: the app shows comments in the conversation and receives the mention push.

`GET` and `PUT notifications` carry a new event key `mention` next to `needs_you`, `turn_finished`, `stack_usage`, `pull_request` and `request_started`. It is on by default. A push with this event says `<first name> mentioned you: ` and the first 80 characters of the comment, and goes to a mentioned person who can see the thread and has not got it open. The contract fixtures `notifications` and `notifications-updated` gain the `mention` key.
