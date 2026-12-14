#### Observation labels (2026-12-14)

No change of shape, so the protocol stays 1. `kindLabel` in `GET observations` is now a short reason in plain words for every kind, such as `Already on it`, and never a machine key. `sourceLabel` names both CI intakes `CI`. Do not match on either text: use `kind` and `source`.

Contract fixture: `observations`.
