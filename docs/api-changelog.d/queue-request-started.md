#### Request started push and the handover line (2026-12-07)

Additions, so the protocol stays 1.

`GET` and `PUT notifications` carry a new event key `request_started` next to `needs_you`, `turn_finished`, `stack_usage` and `pull_request`. It is on by default, like the others. A push with this event says `Claude started your request: ` and the first 80 characters of the request, and goes only to the person who wrote the request, only in a thread that more than one person works in.

The `action` thread event has a new kind `queue.started`: Claude started the next waiting request. `actor` is the person the request is from (a person without a Yak account appears under their name, with a null `id`), `forPerson` is null, `text` is null or the reason the queue resumed by itself (`resumed after the usage limit reset`, `resumed after the Claude account was reconnected`), and a new key `waitedSeconds` is how long the request waited. A thread with one person stores none. The contract fixtures `notifications` and `notifications-updated` gain the `request_started` key.
