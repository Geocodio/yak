#### Decisions can be withdrawn (2026-12-08)

No new routes, so the protocol stays 1. A decision payload gains two fields: `withdrawnAt` (ISO timestamp or `null`) and `withdrawnBy` (the person who withdrew it, or `null`). A withdrawn decision has `state: "withdrawn"`; clients that switch on `state` should treat an unknown value as closed.

The contract fixture `events/decision` shows both fields as `null`.
