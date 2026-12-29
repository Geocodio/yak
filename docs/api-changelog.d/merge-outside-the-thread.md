#### Merge a pull request outside the thread (2026-12-29)

An addition, so the protocol stays 1.

The `armed_merge` event and `armedMerge` have a new key, `isOutside`: true when the pull request is not one of the thread that asked. A client then names it with `repo` and `number`. `rowId` is 0 for a pull request that no thread holds.
