---
title: A risky delete no longer stops the thread right away
kind: fix
---
When Claude Code flags a risky `rm`, Claude now rewrites it first. You get a card only if a delete is flagged again in the same turn.
