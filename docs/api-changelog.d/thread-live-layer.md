#### What teammates point at on output (2026-12-06)

People present on the `presence-thread-presence.{id}` channel may also receive three client events while a teammate works on an output. None is stored, none is sent while only one person is in the thread, and the sender is the channel member that sent it, never a field of the payload. Clients that do not handle them ignore them.

- `client-where`: `{"target": string | null, "path": string | null, "scrollY": number | null}`. The output the person has open: `target` is `app`, `file:{id}`, `thread:{id}` or `code:{path}`, `null` when none. `path` is the address path on the running app, `scrollY` a fraction from 0 to 1 on a shared file.
- `client-cursor`: `{"target": string, "path": string | null, "anchor": object | null, "x": number, "y": number, "mode": "point" | "note"}`. A pointer on an element of a shared file, with `x` and `y` as fractions of that element; `anchor` is `null` when the pointer left the file.
- `client-note-draft`: `{"target": string, "path": string | null, "anchor": object, "text": string | null}`. A note being typed, at most 1000 characters; `text` is `null` when the draft ended.

The HTTP payloads do not change, so no contract fixture changes.
