#### Who is in a thread, and who is writing (2026-12-05)

The member info of the `presence-thread-presence.{id}` channel gains `firstName`, `initials`, `avatarUrl` and `colour`, the same person reference the thread page uses. `colour` is a number from 1 to 5, or null until the person has acted in a thread with shared work. `id` and `name` are unchanged; no email is shared.

People present on that channel may also receive the client event `client-typing` with `{"mode": "ask" | "comment" | null}` while a teammate writes. It never carries text, is not stored, and the sender is the channel member that sent it. Clients that do not handle it ignore it.
