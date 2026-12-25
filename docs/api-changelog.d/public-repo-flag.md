#### Public repo flag and `public_text` (2026-12-14)

An addition, so the protocol stays 1. `GET threads/{thread}` has `thread.isPublicRepo`, and each row of `GET threads` has `isPublicRepo`: true when the thread works under the limits of a public repo (private repos and connections are off, and its pull request is public). Each sub-thread row inside `children` carries its own value, and a research sub-thread has the value of its parent.

Thread rows can also carry the `needsYouReason` `public_text` ("Waits for you"): a sub-thread of a public repo has a text to check before it goes out. The app opens the thread as a web page to decide, so there is no native endpoint for it.

Since 2026-12-25 Yak no longer sends `public_text`: nothing waits for a check any more. An app that still knows the value needs no change.
