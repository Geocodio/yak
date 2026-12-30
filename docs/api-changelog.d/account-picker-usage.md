#### Usage of each account in the account picker (2026-12-30)

`GET /api/app/v1/threads/new`: every account in `picker.accounts` has two new keys, `fiveHour` and `weekly`. Each is `{percent, resetsAt}`, the share of that limit the account has used by its last turn in Yak, or null. Null means that there is no recent reading or that the account has no such limit. Count a `resetsAt` in the past as 0%. Additive, so the protocol stays 1.

Contract fixture: `thread-new`.
