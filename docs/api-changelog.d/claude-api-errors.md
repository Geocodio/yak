#### The thread says why Claude did not answer (2026-12-29)

The protocol stays 1: an app that does not know the new event and the new entry leaves them out.

- New event `claude.back` with `{cause, seconds}`: Claude writes again after a pause. `cause` is `overloaded`, `rate_limited`, `server_error`, `unreachable` or `yak_connection` after a wait for the API, and `reconnected` when Yak started the session again. `seconds` is how long the pause was.
- New `entry` of role `system` with subtype `api_retry` and `{cause, attempt, maxRetries}`: Claude Code sends a request again. It is over with the next entry of another role.
- The raw words of an API error, such as "API Error: 529 Overloaded", no longer come as an assistant entry, and the `text` of that result entry is null. Its new field `cause` holds the reason when the API did not answer. An error that nothing else explains keeps its words.
