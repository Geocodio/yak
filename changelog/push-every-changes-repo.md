---
title: "Commits in a second repository always reach GitHub"
kind: fix
icon: git-pull-request
---
- Yak pushes the commits of every repository a thread changes after each turn, even when that repository's setup never finished.
- When a push to a second repository fails, the thread now says so and Yak keeps retrying, as it already did for the main repository.
