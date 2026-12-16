#### Repository facet in the thread list (2026-12-15)

An addition under spec 10.3, so the protocol stays 1.

`GET threads` answers `facets.repos`: one entry per repository that a root row of the tab works in (its own repository or one of its sub-threads'), as `{"key": "owner/name", "count": int, "workingCount": int}`, the most threads first. `workingCount` counts the rows that are working now. The workspace and unknown placeholders are left out. Clients that do not know the key can ignore it.

Contract fixtures: `threads`, `threads-review`, `threads-children`.
