#### Switch the Claude account of a thread (2026-12-30)

Additions, so the protocol stays 1.

`GET threads/{thread}/environment` gains `account.icon` and `account.color`, `accountOptions` and `finishingAccount`. `accountOptions` lists the accounts the person can move the thread to, and is null when they cannot. `finishingAccount` is the account that a running turn still uses after a switch, else null. The `notice` of a usage limit or a token problem can have `accountSwitch` with the same options and `suggestedId`. The thread action events `account.switched` and `account.started_over` are new; the first has the earlier account in `from`.
