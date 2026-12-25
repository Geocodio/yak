#### Changes that wait to be saved (2026-12-22)

No new routes, so the protocol stays 1. The composer of a thread gains `savingSince`: the end of the oldest turn whose changes still wait to be stored and pushed (ISO timestamp), or `null` when all are. Clients can say with it that the changes of a finished turn are on their way.

The thread contract fixtures show `savingSince: null`.
