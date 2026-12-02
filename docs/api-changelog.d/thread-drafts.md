#### Reply drafts (2026-12-02)

Additions under spec 10.3, so the protocol stays 1.

New endpoint: `PUT threads/{thread}/draft` with `{"body": "<text>"}` saves the signed-in person's unsent reply for the thread (at most 20000 characters). An empty or `null` body removes it. It answers `204`, `404` for a thread the person cannot see, and is throttled at 120 requests a minute.

New field on thread show: `composer.draft`, the signed-in person's own saved reply, `""` when there is none. Drafts are personal: no one else reads them and they are never broadcast. Sending a composer message clears the sender's draft; a message with an `intent` leaves it.
