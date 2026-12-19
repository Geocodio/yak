---
title: Yak shows when it is updating and keeps your retry queued
kind: feature
icon: refresh-cw
---
- While Yak updates, a strip at the top says so, and working threads read "Paused for update" instead of looking stuck.
- Work held by an update is no longer marked failed. A Retry you press during an update shows as queued, and you can cancel it.
- A run cut off by an update says "Yak restarted before finishing" and offers Continue. A Retry that never started says so and offers Retry again.
