---
title: A risky delete no longer stops the thread right away
kind: fix
---
When Claude Code flags an `rm` because a variable in its path could be empty, Claude now rewrites it first. You get a card only if that happens again in the same turn.
