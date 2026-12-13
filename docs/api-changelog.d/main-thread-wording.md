#### Main thread wording in stack errors (2026-12-13)

Text only, the protocol stays 1. The refusal messages for sub-threads say "main thread" where they said "parent thread", for example "Add it to the main thread instead." A client that shows the `message` as it is needs no change.

The same pass changes other text a client shows as it is: the pull request panel banner says "Yak opens one pull request for each repository it changes", and the recap lines read "Yak: ..." where they read "Claude: ...". No field changes.
