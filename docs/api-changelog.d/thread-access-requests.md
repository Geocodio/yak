#### Access requests on private threads (2026-12-12)

In the thread list, a private thread that a teammate asks to see now reports `needsYouReason` `access_request` to its owner, with a `needsYouLabel` such as "Sam Okafor asks for access". The owner decides on the card in the embedded thread page. `GET threads/{thread}` still answers 404 for a thread the person cannot see.
