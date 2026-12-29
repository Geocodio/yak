#### A request that failed after the work was done has a stop card (2026-12-28)

No new fields, so the protocol stays 1.

`card` is `stopped`, `stopped` says why, and `actions.canRetry` is true when the last request of a thread failed after its task had succeeded. Before, all three were empty. `POST threads/{thread}/retry` then starts a new turn that goes on from there.
